<?php

namespace App\Modules\SeatInventory\Actions;

use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Data\SeatStatus;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\SeatInventory\Data\SeatAvailabilityData;
use App\Modules\SeatInventory\Data\SeatAvailabilityStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

use function Illuminate\Support\enum_value;

class BuildSeatAvailabilityAction
{
    public function __construct(
        private DepartureStopTimeResolver $stopTimeResolver,
    ) {}

    /**
     * @param  EloquentCollection<int, ReservationSegment>|null  $allOccupyingSegments
     * @return Collection<int, SeatAvailabilityData>
     */
    public function handle(
        Departure $departure,
        Stop $originStop,
        Stop $destinationStop,
        ?EloquentCollection $allOccupyingSegments = null,
    ): Collection {
        $departure->loadMissing(['bus.seats']);

        $segments = $allOccupyingSegments === null
            ? $this->loadOverlappingSegments($departure, $originStop, $destinationStop)
            : $this->overlappingFromLoadedSegments($departure, $originStop, $destinationStop, $allOccupyingSegments);

        return $departure->bus->seats
            ->map(function (Seat $seat) use ($segments): SeatAvailabilityData {
                /** @var ReservationSegment|null $segment */
                $segment = $segments->get($seat->id);
                $status = $this->availabilityStatus($seat, $segment);

                return new SeatAvailabilityData(
                    seat: $seat,
                    availabilityStatus: $status,
                    heldUntil: $status === SeatAvailabilityStatus::Held
                        ? $this->expiration($segment)
                        : null,
                );
            })
            ->values();
    }

    /**
     * Count available seats using a pre-loaded collection of ALL occupying
     * segments for the departure (without stop-order filtering). The
     * stop-order overlap is applied in PHP, avoiding a database query per
     * (origin, destination) pair.
     *
     * The departure must already have bus.seats loaded.
     *
     * @param  EloquentCollection<int, ReservationSegment>  $allOccupyingSegments
     */
    public function countAvailableFromLoadedSegments(
        Departure $departure,
        Stop $originStop,
        Stop $destinationStop,
        EloquentCollection $allOccupyingSegments,
    ): int {
        $overlapping = $this->overlappingFromLoadedSegments($departure, $originStop, $destinationStop, $allOccupyingSegments);

        return $departure->bus->seats
            ->filter(function (Seat $seat) use ($overlapping): bool {
                if (! $seat->sellable || enum_value($seat->status) !== SeatStatus::Active->value) {
                    return false;
                }

                /** @var ReservationSegment|null $segment */
                $segment = $overlapping->get($seat->id);

                return $segment === null
                    || ! in_array($segment->status, ReservationSegmentStatus::occupyingCases(), true);
            })
            ->count();
    }

    /**
     * @param  EloquentCollection<int, ReservationSegment>  $segments
     * @return Collection<int, ReservationSegment>
     */
    private function overlappingFromLoadedSegments(Departure $departure, Stop $originStop, Stop $destinationStop, EloquentCollection $segments): Collection
    {
        $originOrder = $this->stopTimeResolver->circulationIndexOf($departure, $originStop);
        $destinationOrder = $this->stopTimeResolver->circulationIndexOf($departure, $destinationStop);

        return $segments->where('origin_stop_order', '<', $destinationOrder)
            ->where('destination_stop_order', '>', $originOrder)
            ->keyBy('seat_id');
    }

    /**
     * Load occupying reservation segments across candidate departures, without
     * stop-order filtering. The caller filters by stop-order in PHP.
     *
     * @param  list<int>  $departureIds
     * @return EloquentCollection<int, ReservationSegment>
     */
    public function loadOccupyingSegmentsForDepartures(array $departureIds): EloquentCollection
    {
        return ReservationSegment::query()
            ->whereIntegerInRaw('departure_id', $departureIds)
            ->whereIn('status', ReservationSegmentStatus::occupyingValues())
            ->with(['reservation:id,expires_at'])
            ->get(['id', 'departure_id', 'reservation_id', 'seat_id', 'status', 'origin_stop_order', 'destination_stop_order']);
    }

    /**
     * @return Collection<int, ReservationSegment>
     */
    private function loadOverlappingSegments(Departure $departure, Stop $originStop, Stop $destinationStop): Collection
    {
        $originOrder = $this->stopTimeResolver->circulationIndexOf($departure, $originStop);
        $destinationOrder = $this->stopTimeResolver->circulationIndexOf($departure, $destinationStop);

        return ReservationSegment::query()
            ->whereBelongsTo($departure)
            ->whereIn('status', ReservationSegmentStatus::occupyingValues())
            ->where('origin_stop_order', '<', $destinationOrder)
            ->where('destination_stop_order', '>', $originOrder)
            ->with(['reservation:id,expires_at'])
            ->get(['id', 'reservation_id', 'seat_id', 'status'])
            ->keyBy('seat_id');
    }

    private function availabilityStatus(Seat $seat, ?ReservationSegment $segment): SeatAvailabilityStatus
    {
        if (! $seat->sellable || enum_value($seat->status) !== SeatStatus::Active->value) {
            return SeatAvailabilityStatus::Blocked;
        }

        if ($segment === null) {
            return SeatAvailabilityStatus::Available;
        }

        return match ($segment->status) {
            ReservationSegmentStatus::Held => SeatAvailabilityStatus::Held,
            ReservationSegmentStatus::Confirmed,
            ReservationSegmentStatus::Paid,
            ReservationSegmentStatus::Ticketed,
            ReservationSegmentStatus::Boarded => SeatAvailabilityStatus::Occupied,
            default => SeatAvailabilityStatus::Available,
        };
    }

    private function expiration(?ReservationSegment $segment): ?CarbonImmutable
    {
        $expiresAt = $segment?->reservation?->expires_at;

        return $expiresAt === null ? null : CarbonImmutable::parse((string) $expiresAt);
    }
}
