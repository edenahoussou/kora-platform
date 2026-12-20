<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Jobs\SendReservationWhatsAppNotificationJob;
use App\Modules\Booking\Actions\DescribeReservationDiscountAction;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Fiscalization\Models\FiscalInvoice;
use App\Modules\Ticketing\Actions\BuildTicketLegDataAction;
use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use App\Modules\Ticketing\Actions\GenerateTicketQrCodeAction;
use App\Modules\Ticketing\Actions\ResolveTicketAmountAction;
use App\Modules\Ticketing\Models\Ticket;
use App\Notifications\TicketDeliveryNotification;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/**
 * Renders a single ticket as a standalone Blade page (no dashboard layout)
 * suitable for printing and PDF generation.
 */
class TicketViewController extends Controller
{
    public function __construct(
        private readonly BuildTicketLegDataAction $buildLegData,
        private readonly GenerateTicketQrCodeAction $generateQr,
        private readonly ResolveTicketAmountAction $resolveTicketAmount,
        private readonly GenerateTicketPdfAction $generatePdf,
        private readonly DescribeReservationDiscountAction $describeDiscount,
    ) {}

    public function show(Ticket $ticket, Request $request): Response|JsonResponse
    {
        $this->loadRelations($ticket);
        Gate::authorize('view', $ticket);

        if ($request->wantsJson()) {
            return response()->json($this->viewData($ticket, isPdf: false));
        }

        return response()->view('tickets.show', $this->viewData($ticket, isPdf: false));
    }

    public function pdf(Ticket $ticket, Request $request): Response
    {
        $this->loadRelations($ticket);
        Gate::authorize('view', $ticket);

        $pdf = $this->generatePdf->execute($ticket);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
        ]);
    }

    public function signedPdf(Ticket $ticket): Response
    {
        $pdf = $this->generatePdf->execute($ticket);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
        ]);
    }

    public function resend(Ticket $ticket, string $channel, Request $request): RedirectResponse
    {
        Gate::authorize('view', $ticket);
        $request->validate([
            'include_ticket' => ['sometimes', 'boolean'],
            'include_invoice' => ['sometimes', 'boolean'],
            'whatsapp_number' => ['sometimes', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'email' => ['sometimes', 'required', 'string', 'max:254', 'email:filter'],
        ]);
        $includeTicket = $request->boolean('include_ticket', true);
        $includeInvoice = $request->boolean('include_invoice');
        if (! $includeTicket && ! $includeInvoice) {
            return back()->withErrors(['documents' => 'Sélectionnez au moins un document.']);
        }
        if ($includeInvoice) {
            $invoice = $ticket->reservation->fiscalInvoice;
            if ($invoice?->status !== FiscalInvoiceStatus::Certified) {
                return back()->withErrors(['documents' => 'La facture n’est pas certifiée.']);
            }
            Gate::authorize('view', $invoice);
        }

        $notification = new TicketDeliveryNotification($ticket->withoutRelations(), $includeTicket, $includeInvoice);
        $passenger = $ticket->reservationPassenger;

        if ($channel === 'email') {
            $recordedEmail = trim((string) $passenger?->email);
            $email = $request->input('email', $recordedEmail);
            if ($recordedEmail === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return back()->withErrors(['recipient' => 'Aucune adresse e-mail valide sur ce billet.']);
            }
            if ($includeInvoice && $email !== $recordedEmail) {
                return back()->withErrors(['recipient' => 'La facture ne peut être envoyée qu’à l’adresse e-mail enregistrée.']);
            }

            Notification::route('mail', $email)->notify($notification);
        } else {
            $phone = trim((string) $passenger?->phone);
            if (! preg_match('/^\+?[0-9][0-9 ()-]*$/', $phone) || ! preg_match('/^\d{8,15}$/', preg_replace('/\D/', '', $phone) ?? '')) {
                return back()->withErrors(['recipient' => 'Aucun numéro WhatsApp valide sur ce billet.']);
            }

            $number = $request->input('whatsapp_number', $phone);
            if ($includeInvoice && preg_replace('/\D/', '', $phone) !== preg_replace('/\D/', '', $number)) {
                return back()->withErrors(['recipient' => 'La facture ne peut être envoyée qu’au numéro enregistré.']);
            }

            // The WhatsApp channel already dispatches its own tracked queue job.
            Notification::route('whatsapp', $number)->notifyNow($notification);
        }

        return back();
    }

    public function sendWhatsApp(Ticket $ticket, Request $request): RedirectResponse
    {
        $this->loadRelations($ticket);
        Gate::authorize('view', $ticket);

        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:32'],
        ]);

        $phoneOverride = $request->string('phone')->trim()->value();
        if ($phoneOverride !== '' && ! str_starts_with($phoneOverride, '+')) {
            return back()->withErrors(['phone' => 'Le numéro doit être au format international (ex: +2290197421860).'])->withInput();
        }

        SendReservationWhatsAppNotificationJob::dispatch(
            $ticket->reservation_id,
            $ticket->id,
            $phoneOverride !== '' ? $phoneOverride : null,
        );

        return back()->with('whatsapp_status', 'dispatched');
    }

    private function loadRelations(Ticket $ticket): void
    {
        $ticket->loadMissing([
            'reservation.sellingAgency',
            'reservationPassenger.segments.departure.line',
            'reservationPassenger.segments.departure.bus',
            'reservationPassenger.segments.seat',
            'reservationPassenger.segments.originStop',
            'reservationPassenger.segments.destinationStop',
            'reservation.passengers',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Ticket $ticket, bool $isPdf): array
    {
        $reservation = $ticket->reservation;
        $passenger = $ticket->reservationPassenger;
        $segments = $passenger?->segments?->sortBy('leg_order') ?? collect();

        $legs = $segments->map(fn ($segment): array => $this->legData($segment))->values()->all();

        $firstLeg = $segments->first();
        $lastLeg = $segments->last();
        $originCity = $this->stopCity($firstLeg?->originStop) ?? '—';
        $destinationCity = $this->stopCity($lastLeg?->destinationStop) ?? '—';

        $agency = $reservation?->sellingAgency;
        $fiscalInvoice = FiscalInvoice::query()
            ->where('reservation_id', $reservation?->getKey())
            ->first();

        $passengerName = $passenger !== null
            ? trim($passenger->first_name.' '.$passenger->last_name)
            : '—';

        $passengerDocument = $passenger?->document_number;
        $passengerPhone = $passenger?->phone;

        $qrSvg = $this->generateQr->execute($ticket->qr_code ?? $ticket->uuid);

        $amount = $this->resolveTicketAmount->execute($ticket);
        $currency = $reservation->currency ?? 'XOF';

        $discountLabel = $this->describeDiscount->execute($reservation);
        $originalAmount = $discountLabel !== null
            ? $this->passengerOriginalShare($reservation, $passenger?->getKey())
            : null;
        $discountAmount = $originalAmount !== null ? max(0, $originalAmount - $amount) : null;

        return [
            'isPdf' => $isPdf,
            'ticketUuid' => $ticket->uuid,
            'shortCode' => $ticket->short_code,
            'statusLabel' => 'Payé',
            'originCity' => $originCity,
            'destinationCity' => $destinationCity,
            'passengerName' => $passengerName,
            'passengerPhone' => $passengerPhone,
            'passengerDocument' => $passengerDocument,
            'legs' => $legs,
            'legsCount' => count($legs),
            'mecefUid' => $fiscalInvoice?->mecef_uid,
            'amountLabel' => $this->formatMoney($amount, $currency),
            'discountLabel' => $discountLabel,
            'discountAmountLabel' => $discountAmount !== null && $discountAmount > 0
                ? '-'.$this->formatMoney($discountAmount, $currency)
                : null,
            'originalAmountLabel' => $originalAmount !== null && $originalAmount > $amount
                ? $this->formatMoney($originalAmount, $currency)
                : null,
            'issuedAtLabel' => $this->formatDate($ticket->issued_at),
            'agencyName' => $reservation?->payments()->where('status', 'confirmed')->latest('id')->first()?->seller_snapshot['agency_name'] ?? $agency?->name,
            'channelLabel' => $reservation?->channel?->passengerLabel() ?? 'KORA EXPRESS',
            'qrSvg' => $qrSvg,
            'pdfUrl' => route('tickets.pdf', $ticket),
        ];
    }

    /** Pre-discount share for this passenger, distributed like the invoice lines. */
    private function passengerOriginalShare(Reservation $reservation, ?int $passengerId): ?int
    {
        if ($passengerId === null) {
            return null;
        }

        $actives = $reservation->passengers->where('status', 'active')->values();
        $count = max(1, $actives->count());
        $position = $actives->search(fn ($p): bool => $p->getKey() === $passengerId);
        if ($position === false) {
            return null;
        }

        $total = $this->describeDiscount->originalTotal($reservation);

        return intdiv($total, $count) + ($position < $total % $count ? 1 : 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function legData(ReservationSegment $segment): array
    {
        return $this->buildLegData->execute($segment);
    }

    /**
     * @param  object|null  $stop
     */
    private function stopCity($stop): ?string
    {
        if ($stop === null) {
            return null;
        }

        return $stop->city ?? $stop->name ?? null;
    }

    private function formatMoney(int $amount, string $currency): string
    {
        $formatted = number_format($amount, 0, ',', ' ');

        return $formatted.' '.$currency;
    }

    private function formatDate(?CarbonInterface $date): string
    {
        if ($date === null) {
            return '—';
        }

        return $date->format('d/m/Y');
    }
}
