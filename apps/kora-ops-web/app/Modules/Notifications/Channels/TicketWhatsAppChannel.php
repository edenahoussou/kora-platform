<?php

namespace App\Modules\Notifications\Channels;

use App\Jobs\SendReservationWhatsAppNotificationJob;
use App\Notifications\TicketDeliveryNotification;
use Illuminate\Notifications\AnonymousNotifiable;

class TicketWhatsAppChannel
{
    public function send(AnonymousNotifiable $notifiable, TicketDeliveryNotification $notification): void
    {
        SendReservationWhatsAppNotificationJob::dispatch(
            $notification->ticket->reservation_id,
            $notification->ticket->id,
            $notifiable->routeNotificationFor('whatsapp'),
            $notification->includeTicket,
            $notification->includeInvoice,
        );
    }
}
