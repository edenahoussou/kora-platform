<?php

namespace App\Modules\Parcels\Http\Resources;

use App\Models\User;
use App\Modules\Parcels\Data\ParcelEventKind;
use App\Modules\Parcels\Data\ParcelStatus;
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
        $returnCharge = in_array($parcel->status, [ParcelStatus::ReturnPending, ParcelStatus::Returned], true);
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
        $canViewItineraryOperations = $user !== null && ($user->can('parcels.view') || $canAssign || $canNetwork);
        $canManifest = $user?->can('parcels.manifest') === true;
        $userAgencyId = $user?->agency_id;
        $settings = app(OperationsSettings::class);
        $assignment = $parcel->assignments->sortByDesc('id')->first(fn ($assignment) => $assignment->released_at === null || $assignment->transported_at !== null);
        $departure = $assignment?->departure;
        $handoffEvent = $parcel->latestCustodyEvent;
        $receivedEvent = $handoffEvent !== null && in_array($handoffEvent->kind, ['available', 'returned'], true) ? $handoffEvent : null;
        $deliveredEvent = $handoffEvent !== null && in_array($handoffEvent->kind, ['withdrawn', 'return_handed_over'], true) ? $handoffEvent : null;
        $handoffHub = $handoffEvent !== null ? $handoffEvent->hub : $parcel->custodyHub;
        $labelHub = $parcel->custodyHub ?? $parcel->depositHub;
        $handoffHubAccess = function (?ParcelHub $hub, string $permission) use ($user): bool {
            return $hub !== null
                && $user !== null
                && $user->can($permission)
                && ($user->agency_id === $hub->agency_id || $user->can('parcels.network'));
        };
        $awaitsHandoff = ($parcel->status === ParcelStatus::Available && $parcel->return_due_at?->isFuture() === true)
            || ($parcel->status === ParcelStatus::Returned && $parcel->return_handed_over_at === null);
        $hasReturnCharge = $parcel->charges->contains(fn ($candidate): bool => $candidate->superseded_at === null && $candidate->return_leg);
        $returnFeeSettled = $parcel->status !== ParcelStatus::Returned || ($charge !== null && $chargeSettled);
        $trackingUrl = is_string($parcel->reference) && $parcel->reference !== ''
            ? route('api.v1.parcels.tracking', ['reference' => $parcel->reference])
            : null;
        $inspectionState = match (true) {
            $parcel->status === ParcelStatus::Refused => 'refused',
            $parcel->inspected_at !== null => 'accepted',
            default => 'pending_inspection',
        };
        $events = $parcel->relationLoaded('events')
            ? $parcel->events->sortBy('observed_at')->values()
            : collect();
        $timelineEvents = $events
            ->filter(fn (ParcelEvent $event): bool => ParcelEventKind::isPublic($event->kind))
            ->values();
        $itineraries = $canViewItineraryOperations && $parcel->relationLoaded('itineraries')
            ? $parcel->itineraries->map(fn ($itinerary): array => [
                'uuid' => $itinerary->uuid,
                'revision' => $itinerary->revision,
                'status' => $itinerary->status->value,
                'confirmed_at' => $itinerary->confirmed_at?->toIso8601String(),
                'legs' => $itinerary->legs->map(fn ($leg): array => [
                    'uuid' => $leg->uuid,
                    'order' => $leg->leg_order,
                    'departure_uuid' => $leg->departure?->uuid,
                    'line_code' => $leg->departure?->line?->code,
                    'origin_stop' => $leg->originStop?->name,
                    'origin_city' => $leg->originStop?->city,
                    'destination_stop' => $leg->destinationStop?->name,
                    'destination_city' => $leg->destinationStop?->city,
                    'departure_at' => $leg->planned_departure_at?->toIso8601String(),
                    'arrival_at' => $leg->planned_arrival_at?->toIso8601String(),
                    'capacity_status' => $leg->capacity_status,
                ])->values(),
            ])->values()
            : collect();
        $lastSeenEvent = $events->filter(fn (ParcelEvent $event): bool => ($event->physical_stop_id !== null ? $event->physicalStop->city : $event->hub?->stop?->city) !== null)->last();

        return [
            'uuid' => $parcel->uuid,
            'reference' => $parcel->reference,
            'tracking_url' => $trackingUrl,
            'qr_payload' => $trackingUrl,
            'status' => $parcel->status->value,
            'direction' => $this->direction($parcel, $user),
            'origin' => $parcel->depositHub?->stop?->city,
            'destination' => $parcel->destinationHub?->stop?->city,
            'sender_name' => $parcel->sender_name,
            'recipient_name' => $parcel->recipient_name,
            'contents' => $parcel->contents,
            'weight_grams' => $parcel->weight_grams,
            'declared_grams' => $parcel->declared_grams,
            'declared_value' => $parcel->declared_value,
            'goods_category' => $parcel->goods_category,
            'pricing_zone' => $parcel->pricing_zone?->value,
            'out_of_gauge' => [
                'is_out_of_gauge' => (bool) $parcel->is_out_of_gauge,
                'item' => $parcel->out_of_gauge_item,
                'items' => $parcel->out_of_gauge_items ?? [],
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
            'can_approve_tariff' => $request->user()?->hasRole('agency_manager') === true
                && $request->user()->agency_id === $parcel->depositHub?->agency_id,
            'can_pay' => $canIntake && $parcel->status === ParcelStatus::Weighed && $charge !== null && ! $parcel->incidents->contains(fn ($incident) => $incident->blocking && $incident->resolved_at === null) && $parcel->expires_at->isFuture(),
            'can_resume' => $user !== null && $user->can('resumeAtCounter', $parcel),
            'can_receipt' => $chargeSettled && $handoffHubAccess($parcel->depositHub, 'parcels.intake'),
            'can_label' => $canIntake
                && ParcelLabelDocument::statusAllowsPrinting($parcel->status)
                && is_string($parcel->reference)
                && $parcel->reference !== ''
                && $handoffHubAccess($labelHub, 'parcels.intake'),
            'can_ready' => $parcel->status === ParcelStatus::Registered && $chargeSettled && $canIntake,
            'can_assign' => in_array($parcel->status, [ParcelStatus::Ready, ParcelStatus::Assigned, ParcelStatus::ReturnPending], true)
                && $chargeSettled
                && $canAssign,
            'can_manifest' => $departure !== null
                && $canManifest
                && ($canNetwork || (
                    $userAgencyId !== null
                    && ($parcel->depositHub?->agency_id === $userAgencyId
                        || $parcel->destinationHub?->agency_id === $userAgencyId)
                )),
            'can_receive' => in_array($parcel->status, [ParcelStatus::Arrived, ParcelStatus::ReturnArrived], true)
                && $handoffHubAccess($handoffHub, 'parcels.handoff'),
            'can_release' => $awaitsHandoff && $returnFeeSettled && $handoffHubAccess($handoffHub, 'parcels.handoff'),
            'can_reissue' => $awaitsHandoff && $returnFeeSettled && $handoffHubAccess($handoffHub, 'parcels.override'),
            'can_override_handoff' => $settings->parcelIdentityOverrideEnabled
                && $awaitsHandoff
                && $returnFeeSettled
                && $handoffHubAccess($handoffHub, 'parcels.override'),
            'can_return_charge' => $parcel->status === ParcelStatus::Returned
                && ! $hasReturnCharge
                && $handoffHubAccess($parcel->depositHub, 'parcels.intake'),
            'can_pay_return' => $parcel->status === ParcelStatus::Returned
                && $charge !== null
                && ! $chargeSettled
                && $handoffHubAccess($parcel->depositHub, 'parcels.intake'),
            'can_print_handoff_proof' => $deliveredEvent !== null
                && $handoffHubAccess($deliveredEvent->hub, 'parcels.handoff'),
            'origin_hub_uuid' => $parcel->depositHub?->uuid,
            'destination_hub_uuid' => $parcel->destinationHub?->uuid,
            'custody_hub_uuid' => $parcel->custodyHub?->uuid,
            'custody_physical_stop' => $parcel->custodyPhysicalStop?->name,
            'itineraries' => $itineraries,
            'deposit_hub_uuid' => $parcel->depositHub?->uuid,
            'deposit_hub' => $parcel->depositHub === null ? null : [
                'uuid' => $parcel->depositHub->uuid,
                'kind' => $parcel->depositHub->kind,
                'city' => $parcel->depositHub->stop?->city,
                'name' => $parcel->depositHub->displayName(),
            ],
            'destination_hub' => $parcel->destinationHub === null ? null : [
                'uuid' => $parcel->destinationHub->uuid,
                'kind' => $parcel->destinationHub->kind,
                'city' => $parcel->destinationHub->stop?->city,
                'name' => $parcel->destinationHub->displayName(),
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
            'assigned_departures' => $canViewItineraryOperations ? $parcel->assignments
                ->filter(fn ($assigned): bool => $assigned->released_at === null)
                ->sortBy(fn ($assigned): int => $assigned->itinerary_leg_id !== null ? $assigned->itineraryLeg->leg_order : $assigned->id)
                ->map(fn ($assigned): array => [
                    'departure_uuid' => $assigned->departure?->uuid,
                    'line_code' => $assigned->departure?->line?->code,
                    'origin_city' => $assigned->originStop?->city,
                    'destination_city' => $assigned->destinationStop?->city,
                ])->values() : [],
            'line_name' => $departure?->line?->name,
            'last_seen_city' => $lastSeenEvent === null ? null : ($lastSeenEvent->physical_stop_id !== null ? $lastSeenEvent->physicalStop->city : $lastSeenEvent->hub?->stop?->city),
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
                'tariff_uuid' => $charge->tariffVersion?->uuid,
                'tariff_version' => $charge->tariffVersion?->version_number,
                'deposit_kind' => $parcel->depositHub?->kind,
                'components' => $charge->pricing_snapshot['components'] ?? null,
            ],
            'timeline' => $parcel->relationLoaded('events')
                ? $timelineEvents->map(fn (ParcelEvent $event): array => [
                    'kind' => $event->kind,
                    'observed_at' => $event->observed_at->toIso8601String(),
                    'city' => $event->physical_stop_id !== null ? $event->physicalStop->city : $event->hub?->stop?->city,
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
        return [...self::relations(), 'charges.payments', 'itineraries.legs.departure.line', 'itineraries.legs.originStop', 'itineraries.legs.destinationStop'];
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
        return ['depositHub.stop', 'destinationHub.stop', 'custodyHub.stop', 'custodyPhysicalStop', 'depositHub.stop', 'depositHub.koraPoint', 'destinationHub.koraPoint', 'inspectionHub.stop', 'sellingAgency', 'charges.tariffVersion', 'assignments.departure.line', 'assignments.departure.latestTrackingSession', 'assignments.originStop', 'assignments.destinationStop', 'assignments.itineraryLeg', 'incidents', 'latestCustodyEvent.actor', 'latestCustodyEvent.hub.stop', 'events.hub.stop', 'events.physicalStop'];
    }
}
