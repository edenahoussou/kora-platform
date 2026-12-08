<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Parcels\Models\ParcelAssignment;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Settings\Settings\OperationsSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Computes whether a parcel deposit location can reach a destination hub.
 *
 * Structural reachability is a configuration-time invariant: both stops must
 * belong to the same line and the origin stop must precede the destination
 * stop in the line order. Operational availability is a separate, never
 * persisted calculation over scheduled departures inside the routing horizon.
 */
class ParcelRouting
{
    public function __construct(
        private OperationsSettings $settings,
        private ParcelDepartureCapacity $departureCapacity,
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
        $originStop = $origin->stop;
        $destinationStop = $destination->stop;

        return $originStop !== null && $destinationStop !== null
            && $originStop->line_id === $destinationStop->line_id
            && (int) $originStop->stop_order < (int) $destinationStop->stop_order;
    }

    public function assertStructurallyRoutable(ParcelHub $origin, ParcelHub $destination): void
    {
        abort_unless($this->isActiveHub($origin) && $this->isActiveHub($destination), 409, __('parcels.deposit_locations_inactive'));
        abort_unless($this->isStructurallyRoutable($origin, $destination), 409, __('parcels.route_no_line_both_stops'));
    }

    public function assertOperationallyAvailable(ParcelHub $origin, ParcelHub $destination, int $grams = 0): void
    {
        $this->assertStructurallyRoutable($origin, $destination);
        $availability = $this->availability($origin, $destination);
        abort_if($availability->isEmpty(), 409, __('parcels.no_departure_in_horizon'));

        $hasCapacity = $availability->contains(function (array $row) use ($grams): bool {
            $capacity = $row['capacity_grams'];

            return $capacity === null || ((int) $capacity - (int) $row['reserved_grams']) >= $grams;
        });
        abort_unless($hasCapacity, 409, __('parcels.no_departure_capacity'));
    }

    /** @return Collection<int, Departure> */
    public function departures(ParcelHub $origin, ParcelHub $destination, ?CarbonInterface $from = null): Collection
    {
        $originStop = $origin->stop;
        $destinationStop = $destination->stop;

        if ($originStop === null || $destinationStop === null) {
            return collect();
        }

        $from ??= now();
        $windowEnd = $from->copy()->addDays($this->horizonDays());

        return $this->query($originStop->line_id, $from, $windowEnd)
            ->filter(fn (Departure $departure): bool => $this->departureServes($departure, (int) $originStop->id, (int) $destinationStop->id, $from))
            ->sortBy(fn (Departure $departure): int => $departure->scheduledDepartureAt()->getTimestamp())
            ->values();
    }

    /**
     * @param  Collection<int, ParcelHub>  $hubs
     * @return Collection<int, array{origin: ParcelHub, destination: ParcelHub}>
     */
    public function activeRoutes(Collection $hubs): Collection
    {
        $hubs = $hubs->filter(fn (ParcelHub $hub): bool => $this->isActiveHub($hub) && $hub->stop !== null);
        if ($hubs->isEmpty()) {
            return collect();
        }

        $from = now();
        $departures = $this->query($hubs->pluck('stop.line_id')->unique()->all(), $from, $from->copy()->addDays($this->horizonDays()))
            ->filter(fn (Departure $departure): bool => $departure->scheduledDepartureAt()->gte($from))
            ->groupBy('line_id');

        return $hubs->flatMap(fn (ParcelHub $origin) => $hubs->filter(fn (ParcelHub $destination): bool => $this->isStructurallyRoutable($origin, $destination)
            && ($departures->get($origin->stop->line_id) ?? collect())->contains(
                fn (Departure $departure): bool => $this->departureServes($departure, $origin->stop_id, $destination->stop_id, $from)
            )
        )->map(fn (ParcelHub $destination): array => ['origin' => $origin, 'destination' => $destination])->values())->values();
    }

    /**
     * @return Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}>
     */
    public function availability(ParcelHub $origin, ParcelHub $destination, ?CarbonInterface $from = null): Collection
    {
        return $this->capacityForDepartures($this->departures($origin, $destination, $from));
    }

    /** @return Collection<int, array{departure: Departure, budget: ParcelSouteBudget|null, capacity_grams: int|null, reserved_grams: int}> */
    public function activeHubDepartures(string $date): Collection
    {
        $physicalStopIds = ParcelHub::query()->active()->with('stop')->get()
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

    /**
     * @param  int|array<int, int>  $lineIds
     * @return Collection<int, Departure>
     */
    private function query(int|array $lineIds, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return Departure::query()
            ->whereIn('line_id', (array) $lineIds)
            ->where('status', DepartureStatus::Scheduled)
            ->whereDate('departure_date', '>=', $from->toDateString())
            ->whereDate('departure_date', '<=', $until->toDateString())
            ->with(['line.stops'])
            ->get();
    }

    private function departureServes(Departure $departure, int $originStopId, int $destinationStopId, CarbonInterface $from): bool
    {
        $tripStopIds = $departure->tripStops()->pluck('id');
        $originIndex = $tripStopIds->search($originStopId, true);
        $destinationIndex = $tripStopIds->search($destinationStopId, true);

        return $originIndex !== false && $destinationIndex !== false
            && $originIndex < $destinationIndex
            && $departure->scheduledDepartureAt()->greaterThanOrEqualTo($from);
    }
}
