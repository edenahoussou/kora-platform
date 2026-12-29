<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Notifications\Services\OpsNotifier;
use App\Modules\Notifications\Services\Sms\SmsClientContract;
use App\Modules\Notifications\Services\WhatsApp\WhatsAppMessageDispatcher;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelOutbox;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ParcelNotifications
{
    private const CLAIM_TTL_MINUTES = 15;

    private const RETRY_DELAY_MINUTES = 15;

    public function registrationPaid(Parcel $parcel, Payment $payment): void
    {
        [$departure, $arrival, $tracking] = $this->shipmentDetails($parcel);
        $amount = number_format($payment->amount, 0, ',', ' ');
        $currency = $payment->currency === 'XOF' ? 'FCFA' : $payment->currency;

        $this->enqueue($parcel, 'registered', 'registered', $parcel->sender_phone,
            "Bonjour {$parcel->sender_name}, votre colis KORA Express de référence {$parcel->reference} a bien été enregistré et vous avez réglé {$amount} {$currency}. Vous l’avez déposé à {$departure} et votre destinataire pourra le retirer à {$arrival} dès qu’il sera disponible. Vous pouvez suivre son acheminement ici : {$tracking}");
    }

    public function notifyRecipient(Parcel $parcel): ParcelOutbox
    {
        [$departure, $arrival, $tracking] = $this->shipmentDetails($parcel);

        return $this->enqueue($parcel, 'recipient_dispatch_notice', 'recipient_dispatch_notice', $parcel->recipient_phone,
            "Bonjour {$parcel->recipient_name}, un colis KORA Express de référence {$parcel->reference} a été déposé pour vous à {$departure}. Vous pourrez le retirer à {$arrival} dès qu’il sera disponible. Vous pouvez suivre son acheminement ici : {$tracking}");
    }

    /** @return array{string, string, string} */
    private function shipmentDetails(Parcel $parcel): array
    {
        $parcel->loadMissing(['depositHub.stop', 'destinationHub.stop']);
        $places = [];
        foreach ([$parcel->depositHub, $parcel->destinationHub] as $hub) {
            $city = $hub?->stop?->city;
            $point = $hub?->displayName();
            $places[] = $city && $point && $city !== $point
                ? "{$city} ({$point})"
                : ($point ?: ($city ?: 'l’agence KORA'));
        }

        return [$places[0], $places[1], route('api.v1.parcels.tracking', ['reference' => $parcel->reference])];
    }

    public function milestone(Parcel $parcel, string $kind): void
    {
        if ($this->declinedAtCounter($parcel, $kind)) {
            return;
        }

        [$phone, $message] = match ($kind) {
            'ready' => [$parcel->sender_phone, "Votre colis {$parcel->reference} est prêt à expédier."],
            'in_transit' => [$parcel->recipient_phone, "Votre colis {$parcel->reference} est en transit."],
            'arrived' => [$parcel->recipient_phone, "Votre colis {$parcel->reference} est arrivé. Attendez le code de retrait."],
            'withdrawn' => [$parcel->sender_phone, "Votre colis {$parcel->reference} a été retiré."],
            'return_pending' => [$parcel->sender_phone, "Le retour de votre colis {$parcel->reference} est en préparation."],
            default => throw new \InvalidArgumentException("Unknown parcel milestone: {$kind}."),
        };

        $this->enqueue($parcel, $kind, $kind, $phone, $message);
    }

    /**
     * Respecte les cases décochées au guichet. Le code de retrait et les
     * incidents ne passent pas par ici : ils partent toujours.
     */
    private function declinedAtCounter(Parcel $parcel, string $kind): bool
    {
        $choice = match ($kind) {
            'ready' => 'sender_notify',
            'arrived' => 'recipient_notify',
            default => null,
        };

        return $choice !== null
            && ($parcel->registrationEvent()->first()?->details[$choice] ?? true) === false;
    }

    public function enqueue(Parcel $parcel, string $key, string $kind, string $phone, string $message, ?CarbonInterface $dueAt = null): ParcelOutbox
    {
        // La clé unique porte le cycle de vie complet : un rejeu ne crée jamais
        // une seconde ligne d'outbox ni un second envoi.
        return ParcelOutbox::query()->createOrFirst(['key' => $parcel->uuid.':'.$key], [
            'parcel_id' => $parcel->id,
            'kind' => $kind,
            'payload' => ['phone' => $phone, 'message' => $message],
            'due_at' => $dueAt ?? now(),
        ]);
    }

    public function incident(Parcel $parcel, string $incidentUuid, bool $blocking = false): void
    {
        $this->enqueue($parcel, 'incident:'.$incidentUuid, 'incident', $parcel->sender_phone,
            "Un incident est en cours de traitement pour le colis {$parcel->reference}.");
        DB::afterCommit(fn () => app(OpsNotifier::class)->parcelAlert($parcel, $incidentUuid, false, ['blocking' => $blocking]));
    }

    public function sendPending(WhatsAppMessageDispatcher $whatsApp, SmsClientContract $sms): void
    {
        $staleBefore = now()->subMinutes(self::CLAIM_TTL_MINUTES);

        ParcelOutbox::query()
            ->whereNull('completed_at')
            ->where('due_at', '<=', now())
            ->where(function ($query) use ($staleBefore): void {
                $query->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore);
            })
            ->with('parcel')
            ->eachById(function (ParcelOutbox $candidate) use ($whatsApp, $sms): void {
                $message = $this->claim($candidate);
                if ($message === null) {
                    return;
                }

                $message->loadMissing('parcel');
                if ($this->statusChanged($message)) {
                    $this->complete($message, 'skipped');

                    return;
                }

                $this->deliver($message, $whatsApp, $sms);
            });
    }

    private function claim(ParcelOutbox $candidate): ?ParcelOutbox
    {
        return DB::transaction(function () use ($candidate): ?ParcelOutbox {
            $message = ParcelOutbox::query()->whereKey($candidate->getKey())->lockForUpdate()->first();
            if ($message === null || $message->completed_at !== null || $message->due_at->isFuture()) {
                return null;
            }

            if ($message->claimed_at !== null && $message->claimed_at->gt(now()->subMinutes(self::CLAIM_TTL_MINUTES))) {
                return null;
            }

            $message->forceFill([
                'claimed_at' => now(),
                'claim_token' => (string) Str::uuid(),
            ])->save();

            return $message;
        });
    }

    private function statusChanged(ParcelOutbox $message): bool
    {
        $expectedStatus = match ($message->kind) {
            'reminder', 'withdrawal_code' => ParcelStatus::Available,
            'return_code' => ParcelStatus::Returned,
            default => null,
        };

        return $expectedStatus !== null && $message->parcel?->status !== $expectedStatus;
    }

    private function deliver(ParcelOutbox $message, WhatsAppMessageDispatcher $whatsApp, SmsClientContract $sms): void
    {
        $payload = $message->payload;

        try {
            try {
                $result = $whatsApp->send($payload['phone'], $payload['message']);
                $channel = 'whatsapp';
            } catch (Throwable) {
                $result = $sms->send($payload['phone'], $payload['message'], $message->uuid);
                $channel = 'sms';
            }
        } catch (Throwable) {
            $this->fail($message);

            return;
        }

        $this->complete($message, $channel, $result['message_id'] ?? null);
    }

    private function complete(ParcelOutbox $message, string $channel, ?string $providerMessageId = null): void
    {
        $token = $message->claim_token;

        DB::transaction(function () use ($message, $token, $channel, $providerMessageId): void {
            $row = ParcelOutbox::query()
                ->whereKey($message->getKey())
                ->where('claim_token', $token)
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            $row->forceFill([
                'completed_at' => now(),
                'claimed_at' => null,
                'claim_token' => null,
                'last_error_code' => null,
                'delivered_channel' => $channel,
                'provider_message_id' => $providerMessageId,
            ])->save();
        });
    }

    private function fail(ParcelOutbox $message): void
    {
        $token = $message->claim_token;

        DB::transaction(function () use ($message, $token): void {
            $row = ParcelOutbox::query()
                ->whereKey($message->getKey())
                ->where('claim_token', $token)
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->completed_at !== null) {
                return;
            }

            // Aucun message d'erreur fournisseur n'est conservé : il peut
            // contenir un numéro, un contenu ou un secret de retrait.
            $row->forceFill([
                'claimed_at' => null,
                'claim_token' => null,
                'attempts' => $row->attempts + 1,
                'due_at' => now()->addMinutes(self::RETRY_DELAY_MINUTES),
                'last_error_code' => 'delivery_failed',
            ])->save();
        });
    }
}
