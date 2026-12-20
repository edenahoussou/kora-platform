<?php

namespace App\Notifications;

use App\Modules\Fiscalization\Actions\GenerateFiscalInvoicePdfAction;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Notifications\Channels\TicketWhatsAppChannel;
use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use LogicException;

class TicketDeliveryNotification extends Notification implements ShouldQueue
{
    public function __construct(
        public readonly Ticket $ticket,
        public readonly bool $includeTicket = true,
        public readonly bool $includeInvoice = false,
    ) {}

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return $notifiable->routeNotificationFor('whatsapp') ? [TicketWhatsAppChannel::class] : ['mail'];
    }

    public function message(): string
    {
        return implode("\n", $this->messageLines());
    }

    /** @return non-empty-list<string> */
    private function messageLines(): array
    {
        $passenger = $this->ticket->reservationPassenger;
        $reservation = $this->ticket->reservation;
        $firstName = trim((string) $passenger?->first_name);

        return [
            $firstName !== '' ? "Bonjour {$firstName}," : 'Bonjour,',
            "votre billet KORA BUS {$this->ticket->short_code} est confirmé.",
            'Passager : '.trim($firstName.' '.$passenger?->last_name),
            "Réservation : {$reservation->uuid}",
            "Montant payé : {$reservation->total_amount} {$reservation->currency}",
            'Merci de voyager avec KORA BUS.',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lines = $this->messageLines();
        $mail = (new MailMessage)
            ->subject("Votre billet KORA BUS {$this->ticket->short_code}")
            ->markdown('notifications::email', ['preview' => $lines[1]])
            ->greeting($lines[0])
            ->lines(array_slice($lines, 1));

        foreach ($this->documents(app(GenerateTicketPdfAction::class)) as $pdf) {
            $mail->attachData($pdf['content'], $pdf['filename'], ['mime' => 'application/pdf']);
        }

        return $mail;
    }

    /** @return list<array{content: string, filename: string}> */
    public function documents(GenerateTicketPdfAction $generateTicket): array
    {
        $documents = $this->includeTicket ? [$generateTicket->execute($this->ticket)] : [];
        if ($this->includeInvoice) {
            $invoice = $this->ticket->reservation->fiscalInvoice;
            if ($invoice?->status !== FiscalInvoiceStatus::Certified) {
                throw new LogicException('La facture de cette réservation n’est pas certifiée.');
            }

            $documents[] = app(GenerateFiscalInvoicePdfAction::class)->execute($invoice);
        }

        return $documents;
    }
}
