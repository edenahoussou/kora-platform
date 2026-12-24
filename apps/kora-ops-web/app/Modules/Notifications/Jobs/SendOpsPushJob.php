<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\IdentityAccess\Data\DevicePlatform;
use App\Modules\IdentityAccess\Data\UserDeviceStatus;
use App\Modules\IdentityAccess\Models\UserDevice;
use App\Modules\Notifications\Data\OpsNotificationChannel;
use App\Modules\Notifications\Data\OpsNotificationDeliveryStatus;
use App\Modules\Notifications\Data\OpsNotificationType;
use App\Modules\Notifications\Models\OpsNotificationDelivery;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Notifications\Services\FirebaseMessagingClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

class SendOpsPushJob implements ShouldQueue
{
    use Queueable;

    private const string WEB_PUSH_ICON = '/android-chrome-192x192.png';

    private const string WEB_PUSH_BADGE = '/favicon-32x32.png';

    public int $tries = 3;

    public function __construct(
        public readonly int $eventId,
        public readonly int $deviceId,
        public readonly string $endpointKey,
        public readonly ?string $notificationUuid = null,
    ) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(FirebaseMessagingClient $fcm): void
    {
        $event = OpsNotificationEvent::query()->find($this->eventId);
        $device = UserDevice::query()->whereKey($this->deviceId)->where('status', UserDeviceStatus::Active->value)->first();

        if ($event === null || $device === null || $device->push_token === null) {
            return;
        }

        $delivery = OpsNotificationDelivery::query()->firstOrNew([
            'event_id' => $event->id,
            'recipient_user_id' => $device->user_id,
            'channel' => OpsNotificationChannel::Push->value,
            'endpoint_key' => $this->endpointKey,
        ]);

        if (! $fcm->isServerConfigured()) {
            $delivery->forceFill(['status' => OpsNotificationDeliveryStatus::Skipped, 'error' => 'firebase_not_configured'])->save();

            return;
        }

        $body = $this->safeSummary($event->type->value);
        try {
            // Charge utile minimale pour le deep-link mobile : codes et UUID uniquement.
            $data = [
                'type' => $event->type->value,
                'event_id' => (string) $event->id,
                'action' => $event->type->action()->value,
                'severity' => $event->type->severity()->value,
            ];

            if ($this->notificationUuid !== null) {
                $data['notification_uuid'] = $this->notificationUuid;
            }

            if ($event->departure !== null) {
                $data['departure_uuid'] = $event->departure->uuid;
            }

            $message = [
                'title' => $event->title,
                'body' => $body,
                'data' => $data,
            ];

            if ($device->platform === DevicePlatform::Web) {
                $message = $this->webMessage($message, $event, $device);
            } else {
                $message['platform'] = $device->platform->value;
            }

            $sent = $fcm->send($device->push_token, $message);

            if (! $sent) {
                $device->forceFill(['push_token' => null])->save();
            }

            $delivery->forceFill([
                'notification_uuid' => $this->notificationUuid,
                'status' => $sent ? OpsNotificationDeliveryStatus::Sent : OpsNotificationDeliveryStatus::Skipped,
                'attempts' => $delivery->attempts + 1,
                'error' => $sent ? null : 'invalid_registration_token',
                'delivered_at' => $sent ? now() : null,
            ])->save();
        } catch (Throwable $exception) {
            $delivery->forceFill([
                'notification_uuid' => $this->notificationUuid,
                'status' => OpsNotificationDeliveryStatus::Failed,
                'attempts' => $delivery->attempts + 1,
                'error' => Str::limit($exception->getMessage(), 250, ''),
                'delivered_at' => null,
            ])->save();

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        $device = UserDevice::query()->find($this->deviceId);
        if ($device === null) {
            return;
        }

        OpsNotificationDelivery::query()
            ->where('event_id', $this->eventId)
            ->where('recipient_user_id', $device->user_id)
            ->where('channel', OpsNotificationChannel::Push->value)
            ->where('endpoint_key', $this->endpointKey)
            ->update(['status' => OpsNotificationDeliveryStatus::Failed->value, 'error' => Str::limit($exception->getMessage(), 250, '')]);
    }

    private function safeSummary(string $type): string
    {
        return match ($type) {
            'fiscalization_failed' => 'Une opération de fiscalisation a échoué après ses dernières tentatives.',
            'cash_variance_submitted' => 'Une clôture de caisse avec écart attend votre approbation.',
            OpsNotificationType::AssistedBookingRequested->value => OpsNotificationType::ASSISTED_BOOKING_REQUEST_MESSAGE,
            OpsNotificationType::PaymentNeedsSettlement->value => 'Un paiement encaissé attend une régularisation. Consultez vos notifications.',
            OpsNotificationType::TicketSaleCompleted->value => OpsNotificationType::TICKET_SALE_MESSAGE,
            'assisted_booking_reassigned' => 'Une demande d’assistance vous a été réaffectée.',
            'departure_delayed' => 'Un départ de votre périmètre a été retardé.',
            default => 'Une alerte opérationnelle nécessite votre attention.',
        };
    }

    /**
     * Charge utile Web : icône, badge et tag déterministe (un retry remplace la
     * notification au lieu d'en empiler une seconde) et lien interne au clic.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $message
     * @return array{title: string, body: string, data: array<string, string>, platform: string, link: string, icon: string, badge: string, tag: string}
     */
    private function webMessage(array $message, OpsNotificationEvent $event, UserDevice $device): array
    {
        $link = $this->webLink($event, $device);
        $tag = 'ops-'.$event->uuid;

        return [
            'title' => $message['title'],
            'body' => $message['body'],
            'platform' => DevicePlatform::Web->value,
            'link' => $link,
            'icon' => self::WEB_PUSH_ICON,
            'badge' => self::WEB_PUSH_BADGE,
            'tag' => $tag,
            'data' => array_merge($message['data'], [
                'title' => $message['title'],
                'body' => $message['body'],
                'icon' => self::WEB_PUSH_ICON,
                'badge' => self::WEB_PUSH_BADGE,
                'tag' => $tag,
                'url' => $link,
            ]),
        ];
    }

    private function webLink(OpsNotificationEvent $event, UserDevice $device): string
    {
        if ($event->type === OpsNotificationType::TicketSaleCompleted) {
            $departureUuid = $event->data['departure_uuid'] ?? null;

            return is_string($departureUuid) && $device->user->can('departures.view')
                ? route('departures.show', $departureUuid)
                : route('dashboard');
        }

        $assistedBookingUuid = $event->data['assisted_booking_uuid'] ?? null;

        return is_string($assistedBookingUuid)
            ? route('assisted-bookings.index', ['open' => $assistedBookingUuid])
            : route('dashboard');
    }
}
