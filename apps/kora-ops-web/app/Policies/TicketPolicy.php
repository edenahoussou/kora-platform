<?php

namespace App\Policies;

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketVisibility;
use App\Policies\Concerns\AuthorizesPermissions;

class TicketPolicy
{
    use AuthorizesPermissions;

    public function __construct(private readonly TicketVisibility $visibility) {}

    public function viewAny(User $user): bool
    {
        return $this->visibility->canBrowse($user);
    }

    public function view(User $user, Ticket $ticket): bool
    {
        return $this->visibility->canView($user, $ticket);
    }

    public function issue(User $user): bool
    {
        return $this->allows($user, 'tickets.issue');
    }

    public function cancel(User $user, Ticket $ticket): bool
    {
        return $this->allows($user, 'tickets.cancel');
    }

    public function refund(User $user, Ticket $ticket): bool
    {
        if ($user->isKoraPointUser() || ! $this->visibility->canBrowse($user)) {
            return false;
        }

        $reservation = $ticket->reservation;
        $companySale = $reservation->company_account_id !== null;
        if ($user->agency_id !== null) {
            if ($reservation->selling_agency_id !== $user->agency_id) {
                return false;
            }

            return $companySale
                ? $user->can('tickets.refund-company')
                : $reservation->channel === ReservationChannel::Counter
                    && $user->canAny(['tickets.refund-wallet', 'tickets.refund-cash']);
        }

        return $user->can('tickets.view-network')
            && $user->canAny(['tickets.refund-wallet', 'tickets.refund-external', 'tickets.refund-company'])
            && in_array($reservation->channel, [
                ReservationChannel::Online,
                ReservationChannel::Mobile,
                ReservationChannel::Counter,
                ReservationChannel::CompanyPortal,
            ], true);
    }

    public function regularize(User $user, Ticket $ticket): bool
    {
        if ($user->isKoraPointUser()
            || ! $this->visibility->canBrowse($user)
            || ! $user->can('tickets.regularize')) {
            return false;
        }

        $reservation = $ticket->reservation;
        if ($user->agency_id !== null) {
            return $reservation->selling_agency_id === $user->agency_id
                && $reservation->channel === ReservationChannel::Counter;
        }

        return $user->can('tickets.view-network')
            && in_array($reservation->channel, [
                ReservationChannel::Online,
                ReservationChannel::Mobile,
                ReservationChannel::Counter,
                ReservationChannel::CompanyPortal,
            ], true);
    }
}
