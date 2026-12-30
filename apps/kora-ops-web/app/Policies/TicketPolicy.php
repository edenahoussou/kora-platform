<?php

namespace App\Policies;

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketVisibility;
use App\Policies\Concerns\AuthorizesPermissions;

class TicketPolicy
{
    use AuthorizesPermissions;

    public function __construct(private readonly TicketVisibility $visibility) {}

    private function canSell(User $user, Reservation $reservation): bool
    {
        if (! $this->allows($user, 'tickets.view') || $user->agency_id === null || $user->isKoraPointUser()) {
            return false;
        }

        return match ($reservation->channel) {
            ReservationChannel::Counter => $user->hasAnyRole(['agency_agent', 'agency_manager']) && $user->can('counter-sales.create'),
            ReservationChannel::Onboard => $user->hasRole('conductor') && $user->can('onboard-sales.create'),
            default => false,
        };
    }

    public function viewSaleStatus(User $user, Reservation $reservation, TerminalP501 $terminal): bool
    {
        if ($reservation->selling_agency_id !== null) {
            return $this->viewSold($user, $reservation);
        }

        // An unpaid hold has no cashier yet. Limit this exception to status only.
        return $this->canSell($user, $reservation)
            && $reservation->created_by_user_id === $user->getKey()
            && $reservation->sale_terminal_id === $terminal->getKey()
            && in_array($reservation->status, [ReservationStatus::Held, ReservationStatus::Expired, ReservationStatus::Cancelled, ReservationStatus::Unavailable], true)
            && ! $reservation->payments()->where('status', PaymentStatus::Confirmed)->exists();
    }

    public function viewSold(User $user, Reservation $reservation): bool
    {
        if (! $this->canSell($user, $reservation) || $reservation->selling_agency_id !== $user->agency_id) {
            return false;
        }

        $payments = $reservation->payments()->where('verified_by', $user->getKey())
            ->where('status', PaymentStatus::Confirmed)->whereNotNull('confirmed_at')
            ->whereNull('failure_code')->where('provider', '!=', 'fake');

        if ($reservation->channel === ReservationChannel::Onboard) {
            $payments->whereHas('onboardReceivable', fn ($query) => $query->where('conductor_user_id', $user->getKey()));
        }

        return $payments->exists();
    }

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
