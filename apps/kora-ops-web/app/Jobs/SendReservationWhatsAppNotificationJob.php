<?php

namespace App\Jobs;

use App\Modules\Booking\Models\Reservation;
use App\Modules\Notifications\Data\WhatsAppDeliveryStatus;
use App\Modules\Notifications\Models\WhatsAppDelivery;
use App\Modules\Notifications\Services\WhatsApp\InvalidWhatsAppNumberException;
use App\Modules\Notifications\Services\WhatsApp\WahaReachoutBlockedException;
use App\Modules\Notifications\Services\WhatsApp\WhatsAppMessageDispatcher;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use App\Notifications\TicketDeliveryNotification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class SendReservationWhatsAppNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var array<int, int> */
    public array $backoff = [15, 90, 300];

    // Jobs already waiting in the queue predate document selection.
    public bool $includeTicket = true;

    public bool $includeInvoice = false;

    public function __construct(
        public readonly int $reservationId,
        public readonly int $ticketId,
        public readonly ?string $phoneOverride = null,
        bool $includeTicket = true,
        bool $includeInvoice = false,
    ) {
        $this->includeTicket = $includeTicket;
        $this->includeInvoice = $includeInvoice;

        // Slow path (PDF generation, new-contact throttle, WAHA HTTP call):
        // kept off the default queue so it never blocks lighter jobs.
        $this->onQueue('whatsapp');
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppMessageDispatcher $whatsapp, GenerateTicketPdfAction $generatePdf): void
    {
        try {
            Cache::lock("whatsapp-send-{$this->ticketId}", 300)
                ->block(0, fn () => $this->send($whatsapp, $generatePdf));
        } catch (LockTimeoutException) {
            return;
        }
    }

    private function send(WhatsAppMessageDispatcher $whatsapp, GenerateTicketPdfAction $generatePdf): void
    {
        $reservation = Reservation::query()->with([
            'tickets.reservationPassenger.user',
            'payments',
            'payer',
            'companyAccount',
        ])->findOrFail($this->reservationId);
        $ticket = $reservation->tickets->firstWhere('id', $this->ticketId);
        if ($ticket === null) {
            return;
        }
        $payment = $reservation->payments->firstWhere('status', 'confirmed') ?? $reservation->payments->first();
        $defaultPhone = $this->firstAvailablePhone([
            $payment?->payer_phone,
            $reservation->payer_type->value === 'company' ? $reservation->companyAccount?->phone : $reservation->payer?->phone,
            $ticket->reservationPassenger?->phone,
            $ticket->reservationPassenger?->user?->phone,
        ]);
        $phone = $this->phoneOverride ?? $defaultPhone;

        if (blank($phone)) {
            $delivery = WhatsAppDelivery::query()->firstOrCreate(
                ['ticket_id' => $ticket->id, 'recipient_phone' => ''],
                [
                    'uuid' => (string) Str::uuid(),
                    'reservation_id' => $reservation->id,
                    'provider' => 'genuka',
                    'status' => WhatsAppDeliveryStatus::Skipped,
                    'last_error' => 'Aucun numéro WhatsApp valide pour le payeur ou le passager.',
                ],
            );

            return;
        }

        $phone = $this->normalizePhone((string) $phone);

        $delivery = WhatsAppDelivery::query()->firstOrCreate(
            ['ticket_id' => $ticket->id, 'recipient_phone' => $phone],
            [
                'uuid' => (string) Str::uuid(),
                'reservation_id' => $reservation->id,
                'provider' => 'genuka',
                'status' => WhatsAppDeliveryStatus::Pending,
            ],
        );

        if ($this->phoneOverride !== null) {
            $delivery->update(['status' => WhatsAppDeliveryStatus::Pending, 'last_error' => null]);
        }

        if ($delivery->getRawOriginal('status') === WhatsAppDeliveryStatus::Sent->value) {
            return;
        }

        $ticket->setRelation('reservation', $reservation);
        $notification = new TicketDeliveryNotification($ticket, $this->includeTicket, $this->includeInvoice);

        $this->throttleIfNewContact((string) $phone);

        $delivery->increment('attempts');

        try {
            $documents = $notification->documents($generatePdf);
            $result = null;
            $checkpoint = $this->job?->uuid();
            foreach ($documents as $index => $pdf) {
                // A retry after a failed second upload must not resend the boarding pass.
                if ($checkpoint && $index === 0 && count($documents) > 1 && Cache::has("ticket-pdf-sent:{$checkpoint}")) {
                    continue;
                }

                $caption = $index === 0 ? $notification->message() : 'Votre facture certifiée KORA BUS.';
                $result = $whatsapp->send($phone, $caption, base64_encode($pdf['content']), $pdf['filename']);
                if ($checkpoint && $index === 0 && count($documents) > 1) {
                    Cache::put("ticket-pdf-sent:{$checkpoint}", true, now()->addHour());
                }
            }
            if ($result === null) {
                throw new \LogicException('Aucun document à envoyer.');
            }
            $delivery->update(['provider' => $result['provider'], 'status' => WhatsAppDeliveryStatus::Sent, 'provider_message_id' => $result['message_id'], 'sent_at' => now(), 'last_error' => $result['fallback_error']]);
        } catch (InvalidWhatsAppNumberException $invalidNumberException) {
            $delivery->update([
                'provider' => 'waha',
                'status' => WhatsAppDeliveryStatus::InvalidNumber,
                'last_error' => $invalidNumberException->getMessage(),
            ]);
        } catch (WahaReachoutBlockedException $blockedException) {
            $delivery->update([
                'provider' => 'waha',
                'status' => WhatsAppDeliveryStatus::Skipped,
                'last_error' => $blockedException->getMessage(),
            ]);
        } catch (Throwable $exception) {
            $delivery->update(['provider' => 'waha', 'status' => WhatsAppDeliveryStatus::Failed, 'last_error' => $exception->getMessage()]);
            throw $exception;
        }
    }

    private function throttleIfNewContact(string $phone): void
    {
        $delaySeconds = app(IntegrationsSettings::class)->wahaNewContactDelaySeconds;

        if ($delaySeconds <= 0) {
            return;
        }

        $alreadyContacted = WhatsAppDelivery::query()
            ->where('recipient_phone', $phone)
            ->where('status', WhatsAppDeliveryStatus::Sent->value)
            ->where('sent_at', '>=', now()->subDay())
            ->exists();

        if (! $alreadyContacted) {
            sleep(random_int($delaySeconds, $delaySeconds * 2));
        }
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '22901') && strlen($digits) === 13) {
            $digits = '229'.substr($digits, 5);
        }

        return '+'.$digits;
    }

    /** @param array<int, mixed> $phones */
    private function firstAvailablePhone(array $phones): ?string
    {
        foreach ($phones as $phone) {
            if (is_string($phone) && trim($phone) !== '') {
                return $phone;
            }
        }

        return null;
    }
}
