<?php

namespace App\Modules\Departures\Services;

use App\Casts\UtcDateTime;
use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\Departures\Actions\ResolveDepartureSellabilityAction;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OneOffDeparture;
use App\Modules\Departures\Models\PlannedDeparture;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\DynamicPricing\Models\ServiceClass;
use App\Modules\Settings\Settings\OperationsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OneOffDepartureService
{
    public const TIMEZONES = [
        'Africa/Porto-Novo' => 'BJ',
        'Africa/Lome' => 'TG',
        'Africa/Accra' => 'GH',
        'Africa/Abidjan' => 'CI',
    ];

    private const CREW = [
        'driver_uuid' => 'driver_id',
        'secondary_driver_uuid' => 'secondary_driver_id',
        'conductor_uuid' => 'conductor_id',
        'mechanic_uuid' => 'mechanic_id',
    ];

    public function __construct(
        private PublicationService $publication,
        private TemplateService $templates,
        private ResolveDepartureSellabilityAction $sellability,
    ) {}

    /** @return list<array{uuid: string, label: string, country: string, city: string}> */
    public function stops(): array
    {
        $stops = PhysicalStop::query()->where('status', 'active')->orderBy('name')
            ->get(['uuid', 'name', 'city', 'country'])
            ->map(fn (PhysicalStop $stop): array => ['uuid' => $stop->uuid, 'label' => $stop->name, 'country' => $stop->country, 'city' => $stop->city])->all();

        return array_values($stops);
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $stops = $this->physicalStops($input['stop_uuids']);
        $start = $this->scheduledAt($input);
        $duration = (int) ($input['duration'] ?? 0);
        $buses = Bus::query()->select('id', 'uuid', 'registration_number', 'seat_count', 'status')
            ->withCount(['seats', 'seats as sellable_seats_count' => fn ($query) => $query->where('status', 'active')->where('sellable', true)])
            ->orderBy('registration_number')->get();
        $activeBusIds = array_values(array_map('intval', $buses->filter(fn (Bus $bus): bool => $this->busIssue($bus) === null)->modelKeys()));
        $busy = $duration > 0
            ? $this->publication->busyBuses($start, $start->addMinutes($duration), $input['timezone'], $activeBusIds)
            : [];

        return [
            'buses' => $buses->map(fn (Bus $bus): array => [
                'uuid' => $bus->uuid,
                'code' => $bus->registration_number,
                'seats' => (int) $bus->getAttribute('sellable_seats_count'),
                'conflict' => $this->busIssue($bus) ?? $busy[$bus->id] ?? null,
            ])->all(),
            'suggestions' => $this->suggestions($stops, $input['date']),
            'cutoffMinutes' => max(0, app(OperationsSettings::class)->saleCutoffMinutes),
            'duplicateBus' => $this->matchingDeparture($stops, $start, $input['id'] ?? null),
        ];
    }

    /** @param Collection<int, PhysicalStop> $points */
    private function matchingDeparture(Collection $points, CarbonImmutable $start, ?string $entryUuid): ?string
    {
        $origin = $points->first()->id;
        $destination = $points->last()->id;
        $departures = Departure::query()->where('scheduled_at', UtcDateTime::databaseValue($start, new Departure))
            ->whereIn('status', ['scheduled', 'boarding'])
            ->when($entryUuid, fn ($query) => $query->whereDoesntHave('oneOff', fn ($oneOff) => $oneOff->where('uuid', $entryUuid)))
            ->with(['line.stops', 'bus'])->get();
        foreach ($departures as $departure) {
            $stops = $departure->tripStops();
            if ($stops->first()?->physical_stop_id === $origin && $stops->last()?->physical_stop_id === $destination) {
                return $departure->bus->registration_number;
            }
        }

        $planned = PlannedDeparture::query()->where('scheduled_at', UtcDateTime::databaseValue($start, new PlannedDeparture))
            ->where('state', '!=', 'excluded')->whereNull('departure_id')->whereNotNull('bus_id')
            ->with(['line.stops', 'bus'])->get();
        foreach ($planned as $occurrence) {
            $stops = $occurrence->line->stops->keyBy('uuid');
            $times = array_column($occurrence->snapshot['stops'], 'stop_uuid');
            if ($stops->get($times[0] ?? '')?->physical_stop_id === $origin
                && $stops->get(end($times))?->physical_stop_id === $destination) {
                return $occurrence->bus?->registration_number;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $input */
    public function save(array $input, User $actor): OneOffDeparture
    {
        $payload = $this->payload($input);

        return DB::transaction(function () use ($actor, $input, $payload): OneOffDeparture {
            $entry = OneOffDeparture::query()->where('uuid', $input['id'])->lockForUpdate()->first();
            if ($entry === null) {
                abort_unless((int) $input['revision'] === 0, 409, 'Ce départ n’est plus disponible.');
                $entry = OneOffDeparture::query()->createOrFirst(['uuid' => $input['id']], [
                    'created_by' => $actor->id, 'revision' => 0,
                    'service_date' => $input['date'], 'payload' => $payload,
                ]);
                $entry = OneOffDeparture::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            }

            $published = $entry->departure_id !== null;
            $same = $entry->payload == $payload && $entry->service_date === $input['date'];
            if ($same && $entry->revision > 0 && ($published === ($input['state'] === 'published'))) {
                return $entry;
            }
            abort_unless($entry->revision === (int) $input['revision'], 409, 'Ce départ a changé. Rechargez le planning avant de le modifier.');

            if ($published) {
                $this->completeFares($entry, $payload, $input, $actor);
            } elseif ($input['state'] === 'published') {
                $departure = $this->publish($input, $payload, $actor);
                $entry->departure_id = $departure->id;
                $entry->setRelation('departure', $departure);
            } else {
                $this->physicalStops($payload['stop_uuids']);
            }

            $entry->fill(['service_date' => $input['date'], 'payload' => $payload, 'revision' => $entry->revision + 1])->save();
            activity()->performedOn($entry)->causedBy($actor)
                ->log($published ? 'programming.one_off.fares_added' : ($entry->departure_id ? 'programming.one_off.published' : 'programming.one_off.draft_saved'));

            return $entry;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function payload(array $input): array
    {
        $order = array_flip($input['stop_uuids']);
        $prices = [];
        foreach ($input['prices'] ?? [] as $price) {
            $key = $price['origin'].':'.$price['destination'];
            if (! isset($order[$price['origin']], $order[$price['destination']])
                || $order[$price['origin']] >= $order[$price['destination']] || array_key_exists($key, $prices)) {
                throw ValidationException::withMessages(['prices' => 'Renseignez un seul prix par segment, dans le sens du trajet.']);
            }

            $prices[$key] = isset($price['amount']) ? (int) $price['amount'] : null;
        }
        ksort($prices);
        if ($input['state'] === 'published') {
            $prices = array_filter($prices);
        }

        return [
            'stop_uuids' => $input['stop_uuids'], 'time' => $input['time'], 'timezone' => $input['timezone'],
            'duration' => isset($input['duration']) ? (int) $input['duration'] : null,
            'bus_uuid' => $input['bus_uuid'] ?? null,
            'crew' => ($input['crew'] ?? []) + array_fill_keys(array_keys(self::CREW), null), 'prices' => $prices,
        ];
    }

    /** @param array<string, mixed> $input
     * @param  array<string, mixed>  $payload
     */
    private function publish(array $input, array $payload, User $actor): Departure
    {
        $start = $this->scheduledAt($input);
        if ($start->lte(now())) {
            throw ValidationException::withMessages(['time' => 'Choisissez un horaire de départ à venir.']);
        }

        $physicalStops = $this->physicalStops($payload['stop_uuids'], lock: true);
        $duration = $payload['duration'];
        if ($duration === null || $duration < $physicalStops->count() - 1) {
            throw ValidationException::withMessages(['duration' => 'Renseignez une durée suffisante pour la desserte.']);
        }

        $bus = Bus::query()->where('uuid', $payload['bus_uuid'])->first();
        if ($bus === null) {
            throw ValidationException::withMessages(['bus_uuid' => 'Choisissez un bus disponible.']);
        }

        $line = $this->resolveOperatingLine($physicalStops);
        $stops = $line->stops()->get();
        $times = [];
        foreach ($stops->values() as $index => $stop) {
            $minute = (int) round($duration * $index / ($stops->count() - 1));
            $times[] = [
                'stop_uuid' => $stop->uuid, 'arrival_minutes' => $index === 0 ? null : $minute,
                'departure_minutes' => $index === $stops->count() - 1 ? null : $minute,
                'timezone' => $index === 0
                    ? $input['timezone']
                    : (array_search($stop->country, self::TIMEZONES, true) ?: $input['timezone']),
            ];
        }

        $crew = User::query()->whereIn('uuid', array_filter($payload['crew']))->with('roles')->get()->keyBy('uuid');
        $crewIds = [];
        foreach (self::CREW as $uuidField => $idField) {
            $crewIds[$idField] = $crew->get($payload['crew'][$uuidField] ?? '')?->id;
        }

        $departure = new Departure($crewIds + [
            'uuid' => (string) Str::uuid(), 'line_id' => $line->id, 'bus_id' => $bus->id,
            'departure_date' => $input['date'], 'departure_time' => $input['time'],
            'scheduled_at' => $start, 'departure_timezone' => $input['timezone'],
            'estimated_arrival_at' => $start->addMinutes($duration)->utc(), 'stop_times' => $times,
            'created_by' => $actor->id, 'status' => 'scheduled',
        ]);

        $this->publication->guardOperationalResources($departure);
        $bus = Bus::query()->whereKey($bus->id)
            ->withCount(['seats', 'seats as sellable_seats_count' => fn ($query) => $query->where('status', 'active')->where('sellable', true)])
            ->first();
        if ($bus === null || ($issue = $this->busIssue($bus)) !== null) {
            throw ValidationException::withMessages(['bus_uuid' => $issue ?? 'Ce bus n’est plus disponible.']);
        }
        $crew = User::query()->whereIn('uuid', array_filter($payload['crew']))->with('roles')->get()->keyBy('uuid');
        $this->templates->validateCrew($payload['crew'], $crew->all());

        $departure->save();
        $departure->setRelation('line', $line);
        $this->storeFares($departure, $payload['prices'], $actor);

        return $departure;
    }

    /** @param Collection<int, PhysicalStop> $points */
    private function resolveOperatingLine(Collection $points): Line
    {
        $key = hash('sha256', implode(':', $points->pluck('uuid')->all()));
        $countries = $points->pluck('country')->unique()->values()->all();
        $line = Line::query()->createOrFirst(['one_off_route_key' => $key], [
            'uuid' => (string) Str::uuid(), 'code' => 'DP-'.strtoupper(substr($key, 0, 16)),
            'name' => Str::limit($points->first()->name.' → '.$points->last()->name, 255, ''),
            'type' => count($countries) > 1 ? 'internationale' : 'nationale',
            'countries_crossed' => $countries,
            'bidirectional' => false, 'status' => 'active',
        ]);
        if ($line->wasRecentlyCreated) {
            $now = now();
            $rows = [];
            foreach ($points->values() as $index => $stop) {
                $rows[] = PhysicalStop::canonicalStopAttributes($stop) + [
                    'uuid' => (string) Str::uuid(), 'line_id' => $line->id, 'physical_stop_id' => $stop->id,
                    'stop_order' => $index + 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('stops')->insert($rows);
        }

        return $line;
    }

    /** @param array<string, mixed> $payload
     * @param  array<string, mixed>  $input
     */
    private function completeFares(OneOffDeparture $entry, array $payload, array $input, User $actor): void
    {
        $stored = $entry->payload;
        $newPrices = array_diff_key($payload['prices'], $stored['prices']);
        if ($input['state'] !== 'published' || $entry->service_date !== $input['date']
            || collect($payload)->except('prices')->all() != collect($stored)->except('prices')->all()
            || array_diff_assoc($stored['prices'], $payload['prices']) !== []) {
            throw ValidationException::withMessages(['prices' => 'Après publication, seuls les prix des segments non tarifés peuvent être ajoutés.']);
        }

        $departure = Departure::query()->whereKey($entry->departure_id)->lockForUpdate()->firstOrFail();
        if ($departure->getRawOriginal('status') !== 'scheduled' || ! $departure->scheduledDepartureAt()->isFuture()) {
            throw ValidationException::withMessages(['prices' => 'Ce départ ne peut plus être tarifé.']);
        }

        $this->storeFares($departure, $newPrices, $actor);
    }

    /** @param array<string, int> $prices */
    private function storeFares(Departure $departure, array $prices, User $actor): void
    {
        if ($prices === []) {
            return;
        }

        $stops = $departure->tripStops()->loadMissing('physicalStop')->keyBy(fn ($stop) => $stop->physicalStop->uuid);
        $serviceClassId = ServiceClass::query()->where('code', ServiceClass::STANDARD_CODE)->firstOrFail()->id;
        $now = now();
        $rows = [];
        foreach ($prices as $segment => $amount) {
            [$origin, $destination] = explode(':', $segment);
            $rows[] = [
                'uuid' => (string) Str::uuid(), 'line_id' => $departure->line_id, 'departure_id' => $departure->id,
                'origin_stop_id' => $stops[$origin]->id, 'destination_stop_id' => $stops[$destination]->id,
                'service_class_id' => $serviceClassId, 'direction' => 'outbound', 'base_amount' => $amount,
                'currency' => 'XOF', 'status' => 'active', 'effective_from' => $departure->departure_date->toDateString(),
                'created_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        DB::table('fares')->insert($rows);
    }

    /** @param list<string> $uuids
     * @return Collection<int, PhysicalStop>
     */
    private function physicalStops(array $uuids, bool $lock = false): Collection
    {
        $stops = PhysicalStop::query()->whereIn('uuid', $uuids)->where('status', 'active')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('uuid');
        if ($stops->count() !== count($uuids)) {
            throw ValidationException::withMessages(['stop_uuids' => 'Un point d’arrêt sélectionné n’est plus actif.']);
        }

        return new Collection(array_map(fn (string $uuid): PhysicalStop => $stops[$uuid], $uuids));
    }

    /** @param Collection<int, PhysicalStop> $stops
     * @return array<string, int>
     */
    private function suggestions(Collection $stops, string $date): array
    {
        $uuids = $stops->pluck('uuid', 'id');
        $originIds = $stops->modelKeys();
        $fares = Fare::query()
            ->join('stops as origin', fn (JoinClause $join) => $join->on('origin.id', 'fares.origin_stop_id')->whereNull('origin.deleted_at')->where('origin.status', 'active'))
            ->join('stops as destination', fn (JoinClause $join) => $join->on('destination.id', 'fares.destination_stop_id')->whereNull('destination.deleted_at')->where('destination.status', 'active'))
            ->join('lines', fn (JoinClause $join) => $join->on('lines.id', 'fares.line_id')->whereNull('lines.deleted_at')->where('lines.status', 'active'))
            ->whereIn('origin.physical_stop_id', $originIds)->whereIn('destination.physical_stop_id', $originIds)
            ->where('fares.status', 'active')->where('fares.currency', 'XOF')
            ->where('fares.effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('fares.effective_until')->orWhere('fares.effective_until', '>=', $date))
            ->orderByDesc('fares.effective_from')->orderByDesc('fares.id')
            ->toBase()->get(['origin.physical_stop_id as origin', 'destination.physical_stop_id as destination', 'fares.base_amount', 'fares.direction']);
        $suggestions = [];
        foreach ($fares as $fare) {
            $key = $uuids[$fare->origin].':'.$uuids[$fare->destination];
            $suggestions[$key] ??= (int) $fare->base_amount;
            if ($fare->direction === 'both') {
                $reverse = $uuids[$fare->destination].':'.$uuids[$fare->origin];
                $suggestions[$reverse] ??= (int) $fare->base_amount;
            }
        }

        return $suggestions;
    }

    private function busIssue(Bus $bus): ?string
    {
        return match (true) {
            $bus->getRawOriginal('status') !== 'active' => 'Ce véhicule n’est pas actif.',
            (int) $bus->getAttribute('seats_count') !== (int) $bus->seat_count => 'Le plan de sièges est incomplet.',
            (int) $bus->getAttribute('sellable_seats_count') < 1 => 'Ce véhicule n’a pas de place vendable.',
            default => null,
        };
    }

    /** @param array<string, mixed> $input */
    private function scheduledAt(array $input): CarbonImmutable
    {
        return CarbonImmutable::parse($input['date'].' '.$input['time'], $input['timezone'])->utc();
    }

    /** @param array<string, string> $filters
     * @return list<array<string, mixed>>
     */
    public function calendar(string $from, string $until, array $filters): array
    {
        if (array_filter(array_intersect_key($filters, array_flip(['programme', 'line', 'exceptions'])))) {
            return [];
        }

        $entries = OneOffDeparture::query()->whereBetween('service_date', [$from, $until])
            ->with(['departure' => fn ($query) => $query->with('line')->withExists('punctualFares')])
            ->orderBy('service_date')->orderBy('id')->get()
            ->filter(function (OneOffDeparture $entry) use ($filters): bool {
                $state = match (true) {
                    $entry->departure_id === null => 'draft',
                    $entry->departure?->getRawOriginal('status') === 'cancelled' => 'excluded',
                    $entry->departure === null => 'excluded',
                    default => 'published',
                };
                $payload = $entry->payload;

                return (empty($filters['state']) ? $state !== 'excluded' : $filters['state'] === $state)
                    && (empty($filters['bus']) || $filters['bus'] === $payload['bus_uuid'])
                    && (empty($filters['person']) || in_array($filters['person'], $payload['crew'], true))
                    && ($filters['direction'] ?? 'outbound') !== 'return';
            })
            ->map(fn (OneOffDeparture $entry): array => $this->serialize($entry))->values()->all();

        return array_values($entries);
    }

    /** @return array<string, mixed> */
    public function serialize(OneOffDeparture $entry): array
    {
        $departure = $entry->departure_id ? $entry->departure : null;
        $payload = $entry->payload;

        return $payload + [
            'id' => $entry->uuid, 'revision' => $entry->revision,
            'date' => $entry->service_date,
            'state' => $entry->departure_id === null ? 'draft' : 'published',
            'departureUuid' => $departure?->uuid,
            'operationalStatus' => $departure?->getRawOriginal('status'),
            'cancelled' => $entry->departure_id !== null && ($departure === null || $departure->getRawOriginal('status') === 'cancelled'),
            'saleClosesAt' => $departure ? $this->sellability->handle($departure)->saleClosesAt->toIso8601String() : null,
        ];
    }
}
