<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Data\LineStatus;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Parcels\Data\ParcelItineraryStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelAssignment;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelItinerary;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Settings\Settings\OperationsSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Searches scheduled Bus departures for a time-feasible parcel journey.
 *
 * The public interface is parcel-specific. It uses the Bus network's physical
 * stops and published stop times, while cargo capacity is evaluated per leg.
 *
 * @phpstan-type ParcelRouteLeg array{departure: Departure, origin_stop: Stop, destination_stop: Stop, departure_at: CarbonImmutable, arrival_at: CarbonImmutable|null, capacity_grams: int|null, reserved_grams: int, available_grams: int|null, capacity_status: string}
 * @phpstan-type ParcelRouteCandidate array{uuid: string, legs: list<ParcelRouteLeg>, departure_at: CarbonImmutable, arrival_at: CarbonImmutable|null, connections_count: int, capacity_status: string, assignable: bool, transfer_wait_minutes: list<int>}
 */
class ParcelRouting
{
    public function __construct(
        private OperationsSettings $settings,
        private ParcelDepartureCapacity $departureCapacity,
        private DepartureStopTimeResolver $stopTimes,
    ) {}

    public function horizonDays(): int
    {
        return max(1, (int) $this->settings->parcelRoutingHorizonDays);
    }

    public function isActiveHub(ParcelHub $hub): bool
    {
        return $hub->enabled && ! $hub->isArchived();
    }

    public function isStructurallyRoutable(ParcelHub $origin, ParcelHub $destination): bool
    {
        return $origin->stop?->physical_stop_id !== null
            && $destination->stop?->physical_stop_id !== null
            && $origin->stop->physical_stop_id !== $destination->stop->physical_stop_id;
    }

    public function assertStructurallyRoutable(ParcelHub $origin, ParcelHub $destination): void
    {
        abort_unless($this->isActiveHub($origin) && $this->isActiveHub($destination), 409, __('parcels.deposit_locations_inactive'));
        abort_unless($this->isStructurallyRoutable($origin, $destination), 409, __('parcels.route_no_line_both_stops'));
    }

    /**
     * A scheduled path is enough to accept an intake. Capacity is surfaced per
     * leg and reserved later, after inspection and payment.
     */
    public function assertOperationallyAvailable(ParcelHub $origin, ParcelHub $destination, int $grams = 0): void
    {
        $this->assertStructurallyRoutable($origin, $destination);
        abort_if($this->search($origin, $destination, $grams)->isEmpty(), 409, __('parcels.no_departure_in_horizon'));
    }

    /**
     * @return Collection<int, array{
     *     uuid: string,
     *     legs: list<array{departure: Departure, origin_stop: Stop, destination_stop: Stop, departure_at: CarbonImmutable, arrival_at: CarbonImmutable|null, capacity_grams: int|null, reserved_grams: int, available_grams: int|null, capacity_status: string}>,
     *     departure_at: CarbonImmutable,
     *     arrival_at: CarbonImmutable|null,
     *     connections_count: int,
     *     capacity_status: string,
     *     assignable: bool,
     *     transfer_wait_minutes: list<int>
     * }>
     */
    public function search(ParcelHub $origin, ParcelHub $destination, int $grams = 0, ?CarbonInterface $from = null): Collection
    {
        if (! $this->isStructurallyRoutable($origin, $destination)) {
            return collect();
        }

        $from = $from === null ? CarbonImmutable::now() : CarbonImmutable::instance($from);
        $departures = $this->scheduledDepartures($from);
        if ($departures->isEmpty()) {
            return collect();
        }

        $capacity = $this->capacityForDepartures($departures)->keyBy(fn (array $row): int => $row['departure']->id);

        return $this->searchInDepartures($origin, $destination, $grams, $from, $departures, $capacity);
    }

    /** @return Collection<int, Departure> */
    public function departures(ParcelHub $origin, ParcelHub $destination, ?CarbonInterface $from = null): Collection
    {
        return $this->search($origin, $destination, 0, $from)
            ->flatMap(fn (array $itinerary): array => array_column($itinerary['legs'], 'departure'))
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, ParcelHub>  $hubs
     * @return Collection<int, array{origin: ParcelHub, destination: ParcelHub, itinerary: ParcelRouteCandidate}>
     */
    public function activeRoutes(Collection $hubs): Collection
    {
        $hubs = $hubs->filter(fn (ParcelHub $hub): bool => $this->isActiveHub($hub) && $hub->stop?->physical_stop_id !== null)->values();
        if ($hubs->isEmpty()) {
            return collect();
        }

        $from = CarbonImmutable::now();
        $departures = $this->scheduledDepartures($from);
        if ($departures->isEmpty()) {
            return collect();
        }
        $capacity = $this->capacityForDepartures($departures)->keyBy(fn (array $row): int => $row['departure']->id);

        /** @var Collection<int, array{origin: ParcelHub, destination: ParcelHub, itinerary: ParcelRouteCandidate}> $routes */
        $routes = collect();
        foreach ($hubs as $origin) {
            foreach ($hubs as $destination) {
                if ($destination->id === $origin->id || ! $this->isStructurallyRoutable($origin, $destination)) {
                    continue;
                }

                foreach ($this->searchInDepartures($origin, $destination, 0, $from, $departures, $capacity) as $itinerary) {
                    $routes->push(['origin' => $origin, 'destination' => $destination, 'itinerary' => $itinerary]);
                }
            }
        }

        return $routes->unique(fn (array $route): string => $route['origin']->id.':'.$route['destination']->id)->values();
    }

    /**
     * Persist a proposed path against a newly created parcel. Older revisions
     * remain available for audit.
     *
     * @param  list<string>|null  $departureUuids
     */
    public function recordProposal(Parcel $parcel, ParcelHub $origin, ParcelHub $destination, int $grams, ?User $actor, ?array $departureUuids = null): ParcelItinerary
    {
        $candidates = $this->search($origin, $destination, $grams);
        $selected = $departureUuids === null
            ? $candidates->first()
            : $candidates->first(fn (array $candidate): bool => array_map(
                fn (array $leg): string => $leg['departure']->uuid,
                $candidate['legs'],
            ) === $departureUuids);

        if ($selected === null) {
            throw ValidationException::withMessages([
                'itinerary_departure_uuids' => 'Le parcours sélectionné n’est plus disponible. Actualisez les itinéraires et réessayez.',
            ]);
        }

        $revision = ((int) $parcel->itineraries()->max('revision')) + 1;
        $itinerary = $parcel->itineraries()->create([
            'revision' => $revision,
            'status' => ParcelItineraryStatus::Proposed,
            'created_by' => $actor?->id,
        ]);

        foreach ($selected['legs'] as $index => $leg) {
            $itinerary->legs()->create([
                'leg_order' => $index + 1,
                'departure_id' => $leg['departure']->id,
                'origin_stop_id' => $leg['origin_stop']->id,
                'destination_stop_id' => $leg['destination_stop']->id,
                'planned_departure_at' => $leg['departure_at'],
                'planned_arrival_at' => $leg['arrival_at'],
                'capacity_grams' => $leg['capacity_grams'],
                'reserved_grams' => $leg['reserved_grams'],
                'available_grams' => $leg['available_grams'],
                'capacity_status' => $leg['capacity_status'],
            ]);
        }

        return $itinerary->load('legs.departure.line', 'legs.originStop.physicalStop', 'legs.destinationStop.physicalStop');
    }

    /** @return Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}> */
    public function availability(ParcelHub $origin, ParcelHub $destination, ?CarbonInterface $from = null): Collection
    {
        return $this->capacityForDepartures($this->departures($origin, $destination, $from));
    }

    /** @return Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}> */
    public function activeHubDepartures(string $date): Collection
    {
        // Replaced versions are included: their parcels still travel to the old stop.
        $physicalStopIds = ParcelHub::query()->where('enabled', true)->whereNull('archived_at')->with('stop')->get()
            ->pluck('stop.physical_stop_id')->filter()->unique()->values();

        if ($physicalStopIds->isEmpty()) {
            return collect();
        }

        $departures = Departure::query()
            ->whereDate('departure_date', $date)
            ->where('status', '!=', DepartureStatus::Cancelled)
            ->whereHas('line.stops', fn ($query) => $query->whereIn('physical_stop_id', $physicalStopIds))
            ->with(['line.stops', 'bus'])
            ->get()
            ->filter(fn (Departure $departure): bool => $departure->tripStops()
                ->contains(fn ($stop): bool => $physicalStopIds->contains($stop->physical_stop_id)));

        return $this->capacityForDepartures($departures);
    }

    /**
     * @param  Collection<int, Departure>  $departures
     * @param  Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}>  $capacity
     * @return Collection<int, ParcelRouteCandidate>
     */
    private function searchInDepartures(
        ParcelHub $origin,
        ParcelHub $destination,
        int $grams,
        CarbonImmutable $from,
        Collection $departures,
        Collection $capacity,
    ): Collection {
        $paths = [];
        $originPhysicalId = (int) $origin->stop->physical_stop_id;
        $destinationPhysicalId = (int) $destination->stop->physical_stop_id;
        $byStop = $this->indexByBoardingStop($departures);
        $this->explore($originPhysicalId, $destinationPhysicalId, $from, null, [], [], [], [], $grams, $byStop, $capacity, $paths);

        return collect($paths)->sort(function (array $left, array $right): int {
            $ready = ($right['assignable'] <=> $left['assignable']);
            if ($ready !== 0) {
                return $ready;
            }

            $arrival = match (true) {
                $left['arrival_at'] === null && $right['arrival_at'] === null => 0,
                $left['arrival_at'] === null => 1,
                $right['arrival_at'] === null => -1,
                default => $left['arrival_at']->getTimestamp() <=> $right['arrival_at']->getTimestamp(),
            };
            if ($arrival !== 0) {
                return $arrival;
            }

            $legs = count($left['legs']) <=> count($right['legs']);

            return $legs !== 0 ? $legs : ($left['departure_at']->getTimestamp() <=> $right['departure_at']->getTimestamp());
        })->values();
    }

    /**
     * @param  list<array{departure: Departure, origin_stop: Stop, destination_stop: Stop, departure_at: CarbonImmutable, arrival_at: CarbonImmutable|null, capacity_grams: int|null, reserved_grams: int, available_grams: int|null, capacity_status: string}>  $legs
     * @param  array<int, true>  $visitedPhysicalIds
     * @param  list<int>  $usedLineIds
     * @param  list<int>  $waits
     * @param  array<int, list<array{departure: Departure, times: list<array{stop: Stop, departure_at: CarbonImmutable|null, arrival_at: CarbonImmutable|null}>, from_index: int}>>  $departuresByStop
     * @param  Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}>  $capacity
     * @param  list<ParcelRouteCandidate>  $results
     */
    private function explore(
        int $currentPhysicalId,
        int $destinationPhysicalId,
        CarbonImmutable $earliest,
        ?CarbonImmutable $latest,
        array $legs,
        array $visitedPhysicalIds,
        array $usedLineIds,
        array $waits,
        int $grams,
        array $departuresByStop,
        Collection $capacity,
        array &$results,
    ): void {
        if (count($legs) >= max(1, (int) $this->settings->parcelRoutingMaxLegs) || count($results) >= 100) {
            return;
        }

        $visitedPhysicalIds[$currentPhysicalId] = true;
        foreach ($departuresByStop[$currentPhysicalId] ?? [] as $entry) {
            $departure = $entry['departure'];
            if (in_array($departure->line_id, $usedLineIds, true)) {
                continue;
            }

            $times = $entry['times'];
            $fromIndex = $entry['from_index'];
            $originStop = $times[$fromIndex]['stop'];
            $departureAt = $times[$fromIndex]['departure_at'];
            if ($departureAt === null || $departureAt->lt($earliest) || ($latest !== null && $departureAt->gt($latest))) {
                continue;
            }
            $previousArrivalAt = $legs === [] ? null : $legs[array_key_last($legs)]['arrival_at'];
            if ($legs !== [] && $previousArrivalAt === null) {
                continue;
            }
            $legWaits = $legs === [] ? $waits : [...$waits, max(
                0,
                (int) (($departureAt->getTimestamp() - $previousArrivalAt->getTimestamp()) / 60),
            )];

            foreach (array_slice($times, $fromIndex + 1) as $destinationEntry) {
                $destinationStop = $destinationEntry['stop'];
                $physicalId = (int) $destinationStop->physical_stop_id;
                if (isset($visitedPhysicalIds[$physicalId])) {
                    continue;
                }
                $arrivalAt = $destinationEntry['arrival_at'];
                if (($arrivalAt === null && $physicalId !== $destinationPhysicalId)
                    || ($arrivalAt !== null && $arrivalAt->lte($departureAt))) {
                    continue;
                }

                $capacityRow = $capacity->get($departure->id);
                $capacityGrams = $capacityRow['capacity_grams'] ?? null;
                $reservedGrams = (int) ($capacityRow['reserved_grams'] ?? 0);
                $availableGrams = $capacityGrams === null ? null : max(0, (int) $capacityGrams - $reservedGrams);
                $capacityStatus = $availableGrams === null
                    ? 'unknown'
                    : ($availableGrams >= $grams ? 'available' : 'insufficient');
                $leg = [
                    'departure' => $departure,
                    'origin_stop' => $originStop,
                    'destination_stop' => $destinationStop,
                    'departure_at' => $departureAt,
                    'arrival_at' => $arrivalAt,
                    'capacity_grams' => $capacityGrams,
                    'reserved_grams' => $reservedGrams,
                    'available_grams' => $availableGrams,
                    'capacity_status' => $capacityStatus,
                ];
                $nextLegs = [...$legs, $leg];

                if ($physicalId === $destinationPhysicalId) {
                    $statuses = array_column($nextLegs, 'capacity_status');
                    $assignable = ! in_array('unknown', $statuses, true) && ! in_array('insufficient', $statuses, true);
                    $results[] = [
                        'uuid' => hash('sha256', implode(':', array_map(fn (array $item): string => $item['departure']->uuid, $nextLegs))),
                        'legs' => $nextLegs,
                        'departure_at' => $nextLegs[0]['departure_at'],
                        'arrival_at' => $arrivalAt,
                        'connections_count' => count($nextLegs) - 1,
                        'capacity_status' => $assignable ? 'available' : (in_array('unknown', $statuses, true) ? 'unknown' : 'insufficient'),
                        'assignable' => $assignable,
                        'transfer_wait_minutes' => $legWaits,
                    ];

                    continue;
                }

                if (count($nextLegs) >= max(1, (int) $this->settings->parcelRoutingMaxLegs)) {
                    continue;
                }

                $margin = max(0, (int) $this->settings->parcelRoutingConnectionMarginMinutes);
                $maxWait = max(0, (int) $this->settings->parcelRoutingMaxWaitHours);
                $nextEarliest = $arrivalAt->addMinutes($margin);
                $nextLatest = $arrivalAt->addHours($maxWait);
                if ($nextEarliest->gt($nextLatest)) {
                    continue;
                }
                $this->explore(
                    $physicalId,
                    $destinationPhysicalId,
                    $nextEarliest,
                    $nextLatest,
                    $nextLegs,
                    $visitedPhysicalIds,
                    [...$usedLineIds, $departure->line_id],
                    $legWaits,
                    $grams,
                    $departuresByStop,
                    $capacity,
                    $results,
                );
            }
        }
    }

    /**
     * Index departures by each physical stop where boarding is possible, with
     * stop times resolved once so exploration never re-derives them.
     *
     * @param  Collection<int, Departure>  $departures
     * @return array<int, list<array{departure: Departure, times: list<array{stop: Stop, departure_at: CarbonImmutable|null, arrival_at: CarbonImmutable|null}>, from_index: int}>>
     */
    private function indexByBoardingStop(Collection $departures): array
    {
        $index = [];

        foreach ($departures as $departure) {
            /** @var list<array{stop: Stop, departure_at: CarbonImmutable|null, arrival_at: CarbonImmutable|null}> $times */
            $times = $departure->tripStops()->values()
                ->map(fn (Stop $stop): array => [
                    'stop' => $stop,
                    'departure_at' => $this->stopTimes->departureAt($departure, $stop),
                    'arrival_at' => $this->stopTimes->arrivalAt($departure, $stop),
                ])
                ->all();

            $last = count($times) - 1;
            $seen = [];
            foreach ($times as $position => $entry) {
                $physicalId = (int) $entry['stop']->physical_stop_id;
                if (isset($seen[$physicalId])) {
                    continue;
                }

                $seen[$physicalId] = true;
                if ($position === $last || $entry['departure_at'] === null) {
                    continue;
                }

                $index[$physicalId][] = [
                    'departure' => $departure,
                    'times' => $times,
                    'from_index' => $position,
                ];
            }
        }

        return $index;
    }

    /** @return Collection<int, Departure> */
    private function scheduledDepartures(CarbonImmutable $from): Collection
    {
        $until = $from->copy()->addDays($this->horizonDays());

        return Departure::query()
            ->whereIn('status', [DepartureStatus::Scheduled, DepartureStatus::Boarding])
            ->whereDate('departure_date', '>=', $from->toDateString())
            ->whereDate('departure_date', '<=', $until->toDateString())
            ->whereHas('line', fn ($query) => $query->where('status', LineStatus::Active))
            ->with(['line.stops.physicalStop', 'bus'])
            ->get()
            ->filter(fn (Departure $departure): bool => $departure->scheduledDepartureAt()->lte($until)
                && $departure->tripStops()->isNotEmpty())
            ->values();
    }

    /**
     * @param  Collection<int, Departure>  $departures
     * @return Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}>
     */
    private function capacityForDepartures(Collection $departures): Collection
    {
        $departureIds = $departures->pluck('id')->all();
        if ($departureIds === []) {
            return collect();
        }

        $this->departureCapacity->loadPassengers($departures);
        $budgets = ParcelSouteBudget::query()->whereIn('departure_id', $departureIds)->get()->keyBy('departure_id');
        $reserved = ParcelAssignment::query()->whereIn('departure_id', $departureIds)->whereNull('released_at')->whereNull('unloaded_at')
            ->join('parcels', 'parcels.id', '=', 'parcel_assignments.parcel_id')
            ->selectRaw('parcel_assignments.departure_id as departure_id, COALESCE(SUM(parcels.weight_grams), 0) as grams')
            ->groupBy('parcel_assignments.departure_id')
            ->pluck('grams', 'departure_id');

        return $departures->map(function (Departure $departure) use ($budgets, $reserved): array {
            $budget = $budgets->get($departure->id);
            if ($budget?->bus_id !== $departure->bus_id) {
                $budget = null;
            }

            return [
                'departure' => $departure,
                'budget' => $budget,
                'capacity_grams' => $this->departureCapacity->effectiveLimit($departure, $budget),
                'reserved_grams' => (int) ($reserved[$departure->id] ?? 0),
            ];
        });
    }
}
