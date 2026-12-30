<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Http\Middleware\EnsureOpsSession;
use App\Modules\Ticketing\Http\Controllers\OpsSoldTicketController;
use App\Modules\Ticketing\Models\Ticket;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets installed versions of KORA OPS Mobile read sold tickets on the passenger
 * routes. Sellers get the exact checks and responses of the `ops/*` routes:
 * terminal, OPS session, then TicketPolicy. They never become ticket owners.
 *
 * Each method returns null when the caller is not a seller on a terminal; the
 * passenger route then answers as usual.
 *
 * @deprecated Remove once every device runs a version calling `ops/bookings/*` and `ops/tickets/*`.
 */
final class LegacySellerTicketAccess
{
    public function __construct(
        private readonly EnsureOpsSession $session,
        private readonly ThrottleRequests $throttle,
        private readonly OpsSoldTicketController $sold,
        private readonly TicketPdfResponder $pdf,
    ) {}

    public function status(Request $request, Reservation $reservation): ?Response
    {
        return $this->serve($request, fn (): Response => $this->sold->status($reservation));
    }

    public function tickets(Request $request, Reservation $reservation): ?Response
    {
        return $this->serve($request, fn (): Response => $this->sold->tickets($reservation));
    }

    public function pdf(Request $request, Ticket $ticket): ?Response
    {
        // Same limiter as the ops route, so both addresses share one quota.
        return $this->serve($request, fn (): Response => $this->throttle->handle(
            $request,
            fn (): Response => $this->sold->pdf($ticket, $this->pdf),
            20,
            1,
            'ops-ticket-pdf',
        ));
    }

    /** @param Closure(): Response $respond */
    private function serve(Request $request, Closure $respond): ?Response
    {
        $user = $request->user();

        if (! $user instanceof User
            || ! $request->hasHeader('X-Terminal-Serial')
            || ! $user->hasAnyRole([SystemRole::AgencyAgent->value, SystemRole::AgencyManager->value, SystemRole::Conductor->value])) {
            return null;
        }

        return $this->session->handle($request, $respond, 'terminal');
    }
}
