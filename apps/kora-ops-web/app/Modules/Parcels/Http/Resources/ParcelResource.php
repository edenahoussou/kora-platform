<?php

namespace App\Modules\Parcels\Http\Resources;

use App\Models\User;
use App\Modules\Parcels\Data\ParcelEventKind;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelLabelDocument;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Parcel */
class ParcelResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $parcel = $this->resource;
        $returnCharge = in_array($parcel->status, ['return_pending', 'returned'], true);
        $charge = $parcel->charges->first(fn ($charge) => $charge->superseded_at === null && $charge->return_leg === $returnCharge);
        $chargeSettled = $charge?->settled_payment_id !== null;
        $activePayment = $charge?->relationLoaded('payments')
            ? $charge->payments
                ->filter(fn ($payment): bool => $payment->status === PaymentStatus::Pending)
                ->sortByDesc('id')
                ->first()
            : null;
        /** @var User|null $user */
        $user = $request->user();
        $canIntake = $user?->can('parcels.intake') === true;
        $canAssign = $user?->can('parcels.assign') === true;
        $canNetwork = $user?->can('parcels.network') === true;
        $canManifest = $user?->can('parcels.manifest') === true;
        $userAgencyId = $user?->agency_id;
        $settings = app(OperationsSettings::class);
        $assignment = $parcel->assignments->sortByDesc('id')->first(fn ($assignment) => $assignment->released_at === null || $assignment->transported_at !== null);
        $departure = $assignment?->departure;
        $handoffEvent = $parcel->latestCustodyEvent;
        $receivedEvent = $handoffEvent !== null && in_array($handoffEvent->kind, ['available', 'returned'], true) ? $handoffEvent : null;
        $deliveredEvent = $handoffEvent !== null && in_array($handoffEvent->kind, ['withdrawn', 'return_handed_over'], true) ? $handoffEvent : null;
        $handoffHub = $handoffEvent !== null ? $handoffEvent->hub : $parcel->custodyHub;
        $labelHub = $parcel->custodyHub ?? $parcel->depositHub ?? $parcel->corridor?->originHub;
        $handoffHubAccess = function (?ParcelHub $hub, string $permission) use ($user): bool {
            return $hub !== null
                && $user !== null
                && $user->can($permission)
                && ($user->agency_id === $hub->agency_id || $user->can('parcels.network'));
        };
        $awaitsHandoff = ($parcel->status === 'available' && $parcel->return_due_at?->isFuture() === true)
            || ($parcel->status === 'returned' && $parcel->return_handed_over_at === null);
        $hasReturnCharge = $parcel->charges->contains(fn ($candidate): bool => $candidate->superseded_at === null && $candidate->return_leg);
        $returnFeeSettled = $parcel->status !== 'returned' || ($charge !== null && $chargeSettled);
        $trackingUrl = is_string($parcel->reference) && $parcel->reference !== ''
            ? route('api.v1.parcels.tracking', ['reference' => $parcel->reference])
            : null;
        $inspectionState = match (true) {
            $parcel->status === 'refused' => 'refused',
            $parcel->inspected_at !== null => 'accepted',
            default => 'pending_inspection',
        };
        $events = $parcel->relationLoaded('events')
            ? $parcel->events->sortBy('observed_at')->values()
            : collect();
        $timelineEvents = $events
            ->filter(fn (ParcelEvent $event): bool => ParcelEventKind::isPublic($event->kind))
            ->values();
        $lastSeenEvent = $events->filter(fn (ParcelEvent $event): bool => $event->hub?->stop?->city !== null)->last();

        return [
            'uuid' => $parcel->uuid,
            'reference' => $parcel->reference,
            'tracking_url' => $trackingUrl,
            'qr_payload' => $trackingUrl,
            'status' => $parcel->status,
            'direction' => $this->direction($parcel, $user),
            'origin' => $parcel->corridor?->originHub?->stop?->city,
            'destination' => $parcel->corridor?->destinationHub?->stop?->city,
            'sender_name' => $parcel->sender_name,
            'recipient_name' => $parcel->recipient_name,
            'contents' => $parcel->contents,
            'weight_grams' => $parcel->weight_grams,
            'declared_grams' => $parcel->declared_grams,
            'declared_value' => $parcel->declared_value,
            'goods_category' => $parcel->goods_category?->value,
            'pricing_zone' => $parcel->pricing_zone?->value,
            'out_of_gauge' => [
                'is_out_of_gauge' => (bool) $parcel->is_out_of_gauge,
                'item' => $parcel->out_of_gauge_item,
            ],
            'inspection_state' => $inspectionState,
            'inspection' => [
                'state' => $inspectionState,
                'category' => $parcel->inspection_category?->value,
                'refusal_reason' => $parcel->inspection_refusal_reason,
                'inspected_at' => $parcel->inspected_at?->toIso8601String(),
                'hub_uuid' => $parcel->inspectionHub?->uuid,
                'hub_name' => $parcel->inspectionHub?->stop?->name,
            ],
            'can_pay' => $canIntake && $parcel->status === 'weighed' && $charge !== null && ! $parcel->incidents->contains(fn ($incident) => $incident->blocking && $incident->resolved_at === null) && $parcel->expires_at->isFuture(),
            'can_receipt' => $canIntake && $chargeSettled,
            'can_label' => $canIntake
                && ParcelLabelDocument::statusAllowsPrinting($parcel->status)
                && is_string($parcel->reference)
                && $parcel->reference !== ''
                && $handoffHubAccess($labelHub, 'parcels.intake'),
            'can_ready' => $parcel->status === 'registered' && $chargeSettled && $canIntake,
            'can_assign' => in_array($parcel->status, ['ready', 'assigned', 'return_pending'], true)
                && $chargeSettled
                && $canAssign,
            'can_manifest' => $departure !== null
                && $canManifest
                && ($canNetwork || (
                    $userAgencyId !== null
                    && ($parcel->corridor?->originHub?->agency_id === $userAgencyId
                        || $parcel->corridor?->destinationHub?->agency_id === $userAgencyId)
                )),
            'can_receive' => in_array($parcel->status, ['arrived', 'return_arrived'], true)
                && $handoffHubAccess($handoffHub, 'parcels.handoff'),
            'can_release' => $awaitsHandoff && $returnFeeSettled && $handoffHubAccess($handoffHub, 'parcels.handoff'),
            'can_reissue' => $awaitsHandoff && $returnFeeSettled && $handoffHubAccess($handoffHub, 'parcels.override'),
            'can_override_handoff' => $settings->parcelIdentityOverrideEnabled
                && $awaitsHandoff
                && $returnFeeSettled
                && $handoffHubAccess($handoffHub, 'parcels.override'),
            'can_return_charge' => $parcel->status === 'returned'
                && ! $hasReturnCharge
                && $handoffHubAccess($parcel->corridor?->originHub, 'parcels.intake'),
            'can_pay_return' => $parcel->status === 'returned'
                && $charge !== null
                && ! $chargeSettled
                && $handoffHubAccess($parcel->corridor?->originHub, 'parcels.intake'),
            'can_print_handoff_proof' => $deliveredEvent !== null
                && $handoffHubAccess($deliveredEvent->hub, 'parcels.handoff'),
            'origin_hub_uuid' => $parcel->corridor?->originHub?->uuid,
            'destination_hub_uuid' => $parcel->corridor?->destinationHub?->uuid,
            'custody_hub_uuid' => $parcel->custodyHub?->uuid,
            'deposit_hub_uuid' => $parcel->depositHub?->uuid,
            'deposit_hub' => $parcel->depositHub === null ? null : [
                'uuid' => $parcel->depositHub->uuid,
                'kind' => $parcel->depositHub->kind,
                'city' => $parcel->depositHub->stop?->city,
                'name' => $parcel->depositHub->displayName(),
            ],
            'destination_hub' => $parcel->corridor?->destinationHub === null ? null : [
                'uuid' => $parcel->corridor->destinationHub->uuid,
                'kind' => $parcel->corridor->destinationHub->kind,
                'city' => $parcel->corridor->destinationHub->stop?->city,
                'name' => $parcel->corridor->destinationHub->displayName(),
            ],
            'selling_agency_uuid' => $parcel->sellingAgency?->uuid,
            'selling_agency' => $parcel->sellingAgency === null ? null : [
                'uuid' => $parcel->sellingAgency->uuid,
                'name' => $parcel->sellingAgency->name,
            ],
            'withdraw_by' => $parcel->return_due_at?->toIso8601String(),
            'return_handed_over_at' => $parcel->return_handed_over_at?->toIso8601String(),
            'handoff' => [
                'received_at' => $receivedEvent?->observed_at?->toIso8601String(),
                'received_by' => $receivedEvent?->actor?->name,
                'delivered_at' => $deliveredEvent?->observed_at?->toIso8601String(),
                'delivered_by' => $deliveredEvent?->actor?->name,
                'hub_uuid' => $handoffHub?->uuid,
                'hub_name' => $handoffHub?->stop?->name,
                'outcome' => $deliveredEvent === null
                    ? null
                    : ($deliveredEvent->kind === 'return_handed_over' ? 'returned' : 'withdrawn'),
                'method' => $deliveredEvent === null
                    ? null
                    : (isset($deliveredEvent->details['identity_type']) ? 'identity' : 'code'),
                'identity_type' => $deliveredEvent?->details['identity_type'] ?? null,
                'attempts' => (int) $parcel->handoff_attempts,
                'max_attempts' => $settings->parcelHandoffMaxAttempts,
                'attempts_remaining' => max(0, $settings->parcelHandoffMaxAttempts - (int) $parcel->handoff_attempts),
            ],
            'expires_at' => $parcel->expires_at->toIso8601String(),
            'updated_at' => $parcel->updated_at?->toIso8601String(),
            'departure_uuid' => $departure?->uuid,
            'line_name' => $departure?->line?->name,
            'last_seen_city' => $lastSeenEvent?->hub?->stop?->city,
            'eta' => $assignment?->unloaded_at?->toIso8601String()
                ?? $departure?->estimated_arrival_at?->copy()->addMinutes($departure->delay_minutes)->toIso8601String(),
            'tracking_updated_at' => $departure?->latestTrackingSession?->last_position_at?->toIso8601String(),
            'incident_open' => $parcel->incidents->contains(fn ($incident) => $incident->resolved_at === null),
            'active_payment' => $activePayment === null ? null : [
                'uuid' => $activePayment->uuid,
                'status' => $activePayment->status->value,
                'provider' => $activePayment->provider,
                'method' => $activePayment->method?->value,
                'amount' => $activePayment->amount,
                'currency' => $activePayment->currency,
                'created_at' => $activePayment->created_at?->toIso8601String(),
                'expires_at' => $activePayment->created_at?->copy()->addMinutes($settings->paymentTimeoutMinutes)->toIso8601String(),
            ],
            'quote' => $charge === null ? null : [
                'uuid' => $charge->uuid,
                'net' => $charge->net,
                'tax' => $charge->tax,
                'total' => $charge->total,
                'currency' => app(GeneralSettings::class)->currency,
                'tariff_uuid' => $charge->tariff?->uuid,
                'tariff_version' => $charge->tariff?->version,
                'deposit_kind' => $charge->tariff?->deposit_kind,
                'base_amount' => $charge->tariff?->base_amount,
                'step_amount' => $charge->tariff?->step_amount,
                'step_grams' => $charge->tariff?->step_grams,
                'maximum_grams' => $charge->tariff?->maximum_grams,
            ],
            'timeline' => $parcel->relationLoaded('events')
                ? $timelineEvents->map(fn (ParcelEvent $event): array => [
                    'kind' => $event->kind,
                    'observed_at' => $event->observed_at->toIso8601String(),
                    'city' => $event->hub?->stop?->city,
                ])->all()
                : [],
        ];
    }

    /**
     * Sens du colis pour le compte courant, calculé côté serveur.
     *
     * `outgoing` si le compte est l’expéditeur, `incoming` s’il accède comme
     * destinataire vérifié (même règle que ParcelAccess::customer()). Null hors
     * contexte client : un agent OPS n’est ni l’un ni l’autre, et deviner le sens
     * à partir du nom serait faux sur les homonymes.
     */
    private function direction(Parcel $parcel, ?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        if ($parcel->sender_user_id === $user->id) {
            return 'outgoing';
        }

        $recipientHash = (string) $parcel->recipient_phone_hash;

        if ($recipientHash !== ''
            && $user->phone !== null
            && hash_equals($recipientHash, ParcelAccess::phoneHash($user->phone))) {
            return 'incoming';
        }

        return null;
    }

    /**
     * Relations du détail : ajoute les paiements de charge au socle commun,
     * qui porte déjà les jalons publics et la dernière ville observée.
     *
     * @return list<string>
     */
    public static function detailRelations(): array
    {
        return [...self::relations(), 'charges.payments'];
    }

    /**
     * Relations communes à la liste et au détail. Les jalons publics sont
     * chargés dans les deux cas : la liste sert timeline et last_seen_city,
     * et le tableau de bord client n'a plus à relire chaque colis.
     *
     * @return list<string>
     */
    public static function relations(): array
    {
        return ['corridor.originHub.stop', 'corridor.destinationHub.stop', 'custodyHub.stop', 'depositHub.stop', 'depositHub.koraPoint', 'corridor.destinationHub.koraPoint', 'inspectionHub.stop', 'sellingAgency', 'charges.tariff', 'assignments.departure.line', 'assignments.departure.latestTrackingSession', 'incidents', 'latestCustodyEvent.actor', 'latestCustodyEvent.hub.stop', 'events.hub.stop'];
    }
}
