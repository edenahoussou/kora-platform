<?php

namespace App\Modules\Booking\Services;

use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Support\Collection;

/**
 * Évalue la fenêtre d'annulation à partir de relations déjà chargées, sans verrou ni exception.
 */
final class CancellationWindow
{
    /**
     * @param  Collection<int, Ticket>  $tickets
     * @param  Collection<int, ReservationSegment>  $segments
     */
    public function isOpen(Reservation $reservation, Collection $tickets, Collection $segments): bool
    {
        if ($reservation->status === ReservationStatus::Boarded) {
            return false;
        }

        if ($segments->isEmpty()) {
            return false;
        }

        if ($tickets->contains(fn (Ticket $ticket): bool => $ticket->status === TicketStatus::Used)) {
            return false;
        }

        if ($segments->contains(fn (ReservationSegment $segment): bool => $segment->status === ReservationSegmentStatus::Boarded)) {
            return false;
        }

        foreach ($segments as $segment) {
            $departure = $segment->departure;

            if ($departure === null) {
                return false;
            }

            if ($departure->status === DepartureStatus::Cancelled) {
                continue;
            }

            if ($departure->status !== DepartureStatus::Scheduled
                || $departure->boarding_started_at !== null
                || $departure->departed_at !== null
                || $departure->arrived_at !== null
                || $departure->scheduledDepartureAt()->lte(now())) {
                return false;
            }
        }

        return true;
    }
}
