<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Modules\Booking\Models\Reservation;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketPdfResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * @group OPS - Billets vendus
 *
 * @authenticated
 *
 * @header X-Terminal-Serial P501-EXAMPLE
 */
final class OpsSoldTicketController
{
    /**
     * Statut de ma vente
     *
     * @urlParam reservation_uuid string required UUID de réservation. Example: 00000000-0000-4000-8000-000000000001
     *
     * @response 200 {"data":{"uuid":"00000000-0000-4000-8000-000000000001","status":"ticketed"}}
     * @response 403 {"message":"This action is unauthorized."}
     */
    public function status(Reservation $reservation): JsonResponse
    {
        Gate::authorize('viewSaleStatus', [Ticket::class, $reservation, request()->attributes->get('terminal')]);

        return response()->json(['data' => ['uuid' => $reservation->uuid, 'status' => $reservation->status->value]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Billets de ma vente
     *
     * @urlParam reservation_uuid string required UUID de réservation. Example: 00000000-0000-4000-8000-000000000001
     *
     * @response 200 {"data":[{"uuid":"00000000-0000-4000-8000-000000000002","short_code":"KABCDEF1","qr_code":"example","issued_at":"2026-12-30T09:00:00+01:00","reservation_uuid":"00000000-0000-4000-8000-000000000001","status":"issued","passenger":{"first_name":"Ada","last_name":"Exemple"},"segments":[{"seat_code":"4B"}]}]}
     * @response 403 {"message":"This action is unauthorized."}
     */
    public function tickets(Reservation $reservation): JsonResponse
    {
        Gate::authorize('viewSold', [Ticket::class, $reservation]);
        $tickets = $reservation->tickets()->whereNotNull('issued_at')->whereIn('status', ['issued', 'used'])
            ->with(['reservation', 'reservationPassenger.segments.departure', 'reservationPassenger.segments.seat', 'reservationPassenger.segments.originStop', 'reservationPassenger.segments.destinationStop'])
            ->orderBy('id')->get();

        return TicketResource::collection($tickets)->response()->header('Cache-Control', 'private, no-store');
    }

    /**
     * Télécharger un billet vendu
     *
     * @urlParam ticket_uuid string required UUID du billet. Example: 00000000-0000-4000-8000-000000000002
     *
     * @response 200 <<binary>> application/pdf
     * @response 403 {"message":"This action is unauthorized."}
     * @response 422 {"error":{"code":"ticket_pdf_unavailable","message":"Le PDF de ce billet n'est pas disponible."}}
     */
    public function pdf(Ticket $ticket, TicketPdfResponder $pdf): Response|JsonResponse
    {
        Gate::authorize('viewSold', [Ticket::class, $ticket->reservation]);
        $response = $pdf->download($ticket);

        if ($response->isSuccessful()) {
            activity('ticketing')
                ->event('sold_ticket_downloaded')
                ->performedOn($ticket)
                ->causedBy(request()->user())
                ->withProperties([
                    'reservation_reference' => $ticket->reservation->reference,
                    'terminal_uuid' => request()->attributes->get('terminal')?->uuid,
                ])
                ->log('ops.sold_ticket.downloaded');
        }

        return $response;
    }
}
