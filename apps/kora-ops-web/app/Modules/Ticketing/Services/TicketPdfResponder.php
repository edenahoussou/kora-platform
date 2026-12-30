<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Throwable;

final class TicketPdfResponder
{
    public function __construct(private readonly GenerateTicketPdfAction $generatePdf) {}

    public function download(Ticket $ticket): Response|JsonResponse
    {
        if ($ticket->issued_at === null || ! in_array($ticket->status, [TicketStatus::Issued, TicketStatus::Used], true)) {
            return response()->json([
                'error' => [
                    'code' => 'ticket_pdf_unavailable',
                    'message' => "Le PDF de ce billet n'est pas disponible.",
                ],
            ], 422);
        }

        try {
            $pdf = $this->generatePdf->execute($ticket);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'error' => [
                    'code' => 'ticket_pdf_generation_failed',
                    'message' => "Le PDF du billet n'a pas pu être généré.",
                ],
            ], 500);
        }

        return response($pdf['content'], Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
            'Content-Length' => (string) strlen($pdf['content']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
