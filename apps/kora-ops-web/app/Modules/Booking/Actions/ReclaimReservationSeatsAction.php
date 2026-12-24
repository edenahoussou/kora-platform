<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Data\SeatStatus;
use App\Modules\BusNetwork\Data\SeatType;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\Departures\Actions\ResolveDepartureSellabilityAction;
use App\Modules\Departures\Models\Departure;
use App\Modules\SeatInventory\Actions\FindOccupiedSeatIdsAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Takes seats back for a reservation whose hold was released before its payment
 * was confirmed: the original seat when it is still free, otherwise another free
 * seat of the same departure (same category first).
 *
 * All or nothing: when one leg cannot be served, no segment is changed.
 */
class ReclaimReservationSeatsAction
{
    public const string DEPARTURE_CLOSED = 'departure_closed';

    public const string NO_SEAT = 'no_seat';

    public function __construct(
        private readonly FindOccupiedSeatIdsAction $findOccupiedSeatIds,
        private readonly ResolveDepartureSellabilityAction $resolveSellability,
    ) {}

    /**
     * @return self::DEPARTURE_CLOSED|self::NO_SEAT|null Null when every seat is secured.
     */
    public function handle(Reservation $reservation): ?string
    {
        try {
            // Nested transaction: a seat conflict only rolls back to this savepoint.
            return DB::transaction(fn (): ?string => $this->reclaim($reservation));
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01') {
                return self::NO_SEAT;
            }

            throw $exception;
        }
    }

    /** @return self::DEPARTURE_CLOSED|self::NO_SEAT|null */
    private function reclaim(Reservation $reservation): ?string
    {
        $released = $reservation->segments()
            ->with(['seat', 'originStop', 'destinationStop'])
            ->whereNotIn('status', ReservationSegmentStatus::occupyingValues())
            ->orderBy('departure_id')
            ->orderBy('id')
            ->get();

        /** @var list<array{ReservationSegment, Seat}> $assignments */
        $assignments = [];

        foreach ($released->groupBy('departure_id') as $departureId => $segments) {
            $departure = Departure::query()->whereKey($departureId)->lockForUpdate()->firstOrFail();

            if (! $this->resolveSellability->handle($departure)->isSellable) {
                return self::DEPARTURE_CLOSED;
            }

            $seats = Seat::query()
                ->where('bus_id', $departure->bus_id)
                ->where('sellable', true)
                ->where('status', SeatStatus::Active->value)
                ->where('type', '!=', SeatType::Crew->value)
                ->get()
                ->sortBy('code', SORT_NATURAL);
            // Passengers whose seat is still free keep it: their seats are never
            // offered to a fellow traveller of the same reservation.
            $originalSeatIds = $segments->pluck('seat_id')->all();
            $taken = [];

            foreach ($segments as $segment) {
                $occupied = $this->findOccupiedSeatIds
                    ->handle($departure, $segment->originStop, $segment->destinationStop)
                    ->merge($taken);
                $free = $seats->reject(fn (Seat $seat): bool => $occupied->contains($seat->id));

                $seat = $free->firstWhere('id', $segment->seat_id);
                if ($seat === null) {
                    $others = $free->reject(fn (Seat $seat): bool => in_array($seat->id, $originalSeatIds, true));
                    $seat = $others->firstWhere('type', $segment->seat->type) ?? $others->first();
                }

                if ($seat === null) {
                    return self::NO_SEAT;
                }

                $taken[] = $seat->id;
                $assignments[] = [$segment, $seat];
            }
        }

        foreach ($assignments as [$segment, $seat]) {
            $previousSeat = $segment->seat;

            // Saved through the model so that a seat change refreshes the manifest.
            $segment->update([
                'seat_id' => $seat->id,
                'status' => ReservationSegmentStatus::Held,
                'released_at' => null,
            ]);

            if ($previousSeat->id !== $seat->id) {
                activity('reservations')
                    ->performedOn($reservation)
                    ->withProperties([
                        'reservation_reference' => $reservation->reference,
                        'segment_uuid' => $segment->uuid,
                        'previous_seat' => $previousSeat->code,
                        'new_seat' => $seat->code,
                    ])
                    ->log('reservation.seat_reassigned_after_late_payment');
            }
        }

        return null;
    }
}
