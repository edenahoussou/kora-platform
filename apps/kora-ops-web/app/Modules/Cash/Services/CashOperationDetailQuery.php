<?php

namespace App\Modules\Cash\Services;

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Cash\Data\CashLedgerStatus;
use App\Modules\Cash\Data\CashSessionStatus;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Http\Resources\OnboardRemittanceResource;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\Gate;

/** Détail métier paresseux d'une ligne du journal unifié de caisse. */
final class CashOperationDetailQuery
{
    /** @return array<string, mixed>|null */
    public function detail(User $user, string $kind, string $event, string $uuid): ?array
    {
        if ($kind === 'movement') {
            return $this->movementDetail($user, $kind, $event, $uuid);
        }

        if ($kind !== 'suivi') {
            return null;
        }

        if (in_array($event, ['onboard_sale_cash', 'onboard_sale_momo', 'onboard_momo_verified', 'onboard_momo_rejected'], true)) {
            return $this->receivableDetail($user, $kind, $event, $uuid);
        }

        if (in_array($event, ['onboard_remittance_declared', 'onboard_remittance_attested', 'onboard_remittance_rejected'], true)) {
            return $this->remittanceDetail($user, $kind, $event, $uuid);
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function movementDetail(User $user, string $kind, string $event, string $uuid): ?array
    {
        $movement = CashMovement::query()
            ->where('uuid', $uuid)
            ->with(['cashSession', 'cashLedger.agencyPaymentAccount', 'creator', 'approver'])
            ->first();

        if ($movement === null) {
            return null;
        }

        Gate::authorize('view', $movement->cashSession);

        $source = $movement->source;
        $payment = $source instanceof Payment ? $source : null;
        $remittance = $source instanceof OnboardRemittance ? $source : $movement->remittance;

        if ($payment !== null) {
            $this->loadSaleRelations($payment);
        }
        if ($remittance !== null) {
            $this->loadRemittanceRelations($remittance);
        }

        return [
            'key' => implode('-', [$kind, $uuid, $event]),
            'movement' => [
                'uuid' => $movement->uuid,
                'type' => $movement->type,
                'description' => $movement->description,
                'direction' => $movement->direction->value,
                'status' => $movement->status->value,
                'amount' => (int) $movement->amount,
                'currency' => $movement->currency,
                'reference' => $movement->reference,
                'destinationLabel' => $movement->destination_label,
                'rejectionReason' => $movement->rejection_reason,
                'occurredAt' => $movement->occurred_at?->toIso8601String(),
                'ledgerKind' => $movement->cashLedger?->kind?->value,
                'accountLabel' => $movement->cashLedger?->agencyPaymentAccount?->label,
                'accountNetwork' => $movement->cashLedger?->agencyPaymentAccount?->network?->value,
                'createdByName' => $movement->creator?->name,
                'approvedByName' => $movement->approver?->name,
            ],
            'payment' => $this->serializePayment($payment),
            'sale' => $this->serializeSale($payment),
            'receivable' => null,
            'remittance' => $this->serializeRemittance($remittance),
            'permissions' => $this->emptyPermissions(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function receivableDetail(User $user, string $kind, string $event, string $uuid): ?array
    {
        $receivable = OnboardReceivable::query()
            ->where('uuid', $uuid)
            ->with(['conductor', 'agency', 'departure.line', 'payment', 'verifier'])
            ->first();

        if ($receivable === null || ! $this->canViewOnboard($user, $receivable->agency_id)) {
            return null;
        }

        if ($receivable->payment !== null) {
            $this->loadSaleRelations($receivable->payment);
        }

        $canVerifyMomo = $this->canManageReceivable($user, $receivable)
            && $receivable->kind === OnboardReceivableKind::MomoDeclared
            && $receivable->verification_status === OnboardMomoVerificationStatus::Pending;

        return [
            'key' => implode('-', [$kind, $uuid, $event]),
            'movement' => null,
            'payment' => $this->serializePayment($receivable->payment),
            'sale' => $this->serializeSale($receivable->payment),
            'receivable' => $this->serializeReceivable($receivable),
            'remittance' => null,
            'permissions' => [
                ...$this->emptyPermissions(),
                'canVerifyMomo' => $canVerifyMomo,
                'canRejectMomo' => $canVerifyMomo,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function remittanceDetail(User $user, string $kind, string $event, string $uuid): ?array
    {
        $remittance = OnboardRemittance::query()->where('uuid', $uuid)->first();

        if ($remittance === null || ! $this->canViewOnboard($user, $remittance->agency_id)) {
            return null;
        }

        $this->loadRemittanceRelations($remittance);

        $isAgencyReceiver = $user->hasRole('agency_manager')
            && $user->can('onboard-receivables.receive-cash')
            && $user->can('onboard-receivables.manage')
            && $user->agency_id !== null
            && $remittance->agency_id !== null
            && (int) $user->agency_id === (int) $remittance->agency_id;
        $isDeclared = $remittance->status === OnboardRemittanceStatus::Declared;
        $hasOpenCashSession = CashSession::query()
            ->where('agent_id', $user->getKey())
            ->where('agency_id', $user->agency_id)
            ->whereDate('business_date', now()->toDateString())
            ->where('status', CashSessionStatus::Open->value)
            ->whereHas('ledgers', fn ($query) => $query
                ->where('kind', 'cash')
                ->where('status', CashLedgerStatus::Open->value))
            ->exists();

        return [
            'key' => implode('-', [$kind, $uuid, $event]),
            'movement' => null,
            'payment' => null,
            'sale' => null,
            'receivable' => null,
            'remittance' => $this->serializeRemittance($remittance),
            'permissions' => [
                ...$this->emptyPermissions(),
                'canReceiveRemittance' => $isDeclared
                    && $isAgencyReceiver
                    && $hasOpenCashSession
                    && $remittance->conductor_confirmed_at !== null
                    && $remittance->receiver_confirmed_at === null,
                'canRejectRemittance' => $isDeclared
                    && $user->can('onboard-receivables.manage')
                    && $user->agency_id !== null
                    && $remittance->agency_id !== null
                    && (int) $user->agency_id === (int) $remittance->agency_id,
            ],
        ];
    }

    /** @return array{canVerifyMomo: false, canRejectMomo: false, canReceiveRemittance: false, canRejectRemittance: false} */
    private function emptyPermissions(): array
    {
        return [
            'canVerifyMomo' => false,
            'canRejectMomo' => false,
            'canReceiveRemittance' => false,
            'canRejectRemittance' => false,
        ];
    }

    private function canViewOnboard(User $user, ?int $agencyId): bool
    {
        if ($user->can('onboard-receivables.view-network')) {
            return true;
        }

        return $agencyId !== null
            && $user->agency_id !== null
            && (int) $user->agency_id === (int) $agencyId
            && $user->can('onboard-receivables.view');
    }

    private function canManageReceivable(User $user, OnboardReceivable $receivable): bool
    {
        return $user->can('onboard-receivables.manage')
            && ($user->can('onboard-receivables.view-network')
                || ($user->agency_id !== null && (int) $user->agency_id === (int) $receivable->agency_id));
    }

    private function loadSaleRelations(Payment $payment): void
    {
        $payment->loadMissing([
            'reservation.creator',
            'reservation.sellingAgency',
            'reservation.passengers',
            'reservation.segments.departure.line',
            'reservation.segments.originStop',
            'reservation.segments.destinationStop',
            'reservation.segments.seat',
            'reservation.tickets',
        ]);
    }

    private function loadRemittanceRelations(OnboardRemittance $remittance): void
    {
        $remittance->loadMissing([
            'conductor',
            'agency',
            'declarer',
            'conductorConfirmer',
            'receiverConfirmer',
            'allocations.receivable.payment.reservation',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function serializePayment(?Payment $payment): ?array
    {
        if ($payment === null) {
            return null;
        }

        return [
            'uuid' => $payment->uuid,
            'method' => $payment->method?->value,
            'amount' => (int) $payment->amount,
            'currency' => $payment->currency,
            'providerReference' => $payment->provider_reference,
            'mobileMoneyNetwork' => $payment->mobile_money_network?->value,
            'payerName' => $payment->payer_name,
            'payerPhone' => $payment->payer_phone,
            'cashReceivedAmount' => $payment->cash_received_amount,
            'changeAmount' => $payment->change_amount,
            'confirmedAt' => $payment->confirmed_at?->toIso8601String(),
            'verifiedAt' => $payment->verified_at?->toIso8601String(),
            'sellerName' => data_get($payment->seller_snapshot, 'name'),
            'sellerRole' => data_get($payment->seller_snapshot, 'role'),
        ];
    }

    /** @return array<string, mixed>|null */
    private function serializeSale(?Payment $payment): ?array
    {
        $reservation = $payment?->reservation;
        if (! $reservation instanceof Reservation) {
            return null;
        }

        $passengers = $reservation->passengers
            ->map(fn (ReservationPassenger $passenger): array => $this->serializePassenger($reservation, $passenger))
            ->values()
            ->all();

        return [
            'uuid' => $reservation->uuid,
            'reference' => $reservation->reference,
            'status' => $reservation->status->value,
            'channel' => $reservation->channel?->value,
            'channelLabel' => $reservation->channel?->passengerLabel(),
            'totalAmount' => (int) $reservation->total_amount,
            'currency' => $reservation->currency,
            'sellerName' => data_get($payment->seller_snapshot, 'name') ?? $reservation->creator?->name,
            'agencyName' => data_get($payment->seller_snapshot, 'agency_name') ?? $reservation->sellingAgency?->name,
            'payerName' => $payment->payer_name ?? data_get($reservation->payer_snapshot, 'name'),
            'payerPhone' => $payment->payer_phone ?? data_get($reservation->payer_snapshot, 'phone'),
            'passengers' => $passengers,
            'legs' => $this->serializeLegs($reservation),
            'ticketCount' => $reservation->tickets->count(),
            'ticketShortCodes' => $reservation->tickets->pluck('short_code')->filter()->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializePassenger(Reservation $reservation, ReservationPassenger $passenger): array
    {
        $segments = $reservation->segments->filter(fn ($segment): bool => $segment->reservation_passenger_id === $passenger->getKey()
            || ($segment->reservation_passenger_id === null && $segment->passenger_index === $passenger->passenger_index));
        $tickets = $reservation->tickets->where('reservation_passenger_id', $passenger->getKey());

        return [
            'uuid' => $passenger->uuid,
            'name' => trim($passenger->first_name.' '.$passenger->last_name),
            'phone' => $passenger->phone,
            'seatCodes' => $segments->map(fn ($segment): ?string => $segment->seat?->code)->filter()->unique()->values()->all(),
            'ticketShortCodes' => $tickets->pluck('short_code')->filter()->values()->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function serializeLegs(Reservation $reservation): array
    {
        return array_values(
            $reservation->segments
                ->groupBy(fn ($segment): string => implode(':', [
                    $segment->leg_order,
                    $segment->departure_id,
                    $segment->origin_stop_id,
                    $segment->destination_stop_id,
                ]))
                ->map(function ($segments): array {
                    $first = $segments->first();

                    return [
                        'lineName' => $first?->departure?->line?->name,
                        'lineCode' => $first?->departure?->line?->code,
                        'scheduledAt' => $first?->departure?->scheduled_at?->toIso8601String(),
                        'origin' => $this->serializeStop($first?->originStop),
                        'destination' => $this->serializeStop($first?->destinationStop),
                        'seatCodes' => $segments->map(fn ($segment): ?string => $segment->seat?->code)->filter()->unique()->values()->all(),
                    ];
                })
                ->values()
                ->all(),
        );
    }

    /** @return array{name: string|null, city: string|null}|null */
    private function serializeStop(?Stop $stop): ?array
    {
        if ($stop === null) {
            return null;
        }

        return ['name' => $stop->name, 'city' => $stop->city];
    }

    /** @return array<string, mixed>|null */
    private function serializeReceivable(?OnboardReceivable $receivable): ?array
    {
        if ($receivable === null) {
            return null;
        }

        $isCash = $receivable->kind === OnboardReceivableKind::CashDue;

        return [
            'uuid' => $receivable->uuid,
            'kind' => $receivable->kind->value,
            'status' => $receivable->status->value,
            'verificationStatus' => $receivable->verification_status?->value,
            'verificationNote' => $receivable->verification_note,
            'verifiedAt' => $receivable->verified_at?->toIso8601String(),
            'verifierName' => $receivable->verifier?->name,
            'amount' => (int) $receivable->amount,
            'currency' => $receivable->currency,
            'remittedAmount' => $isCash ? $receivable->remittedAmount() : null,
            'declaredPendingAmount' => $isCash ? $receivable->declaredPendingAmount() : null,
            'outstandingAmount' => $isCash ? $receivable->outstandingAmount() : null,
            'availableAmount' => $isCash ? $receivable->availableAmount() : null,
            'conductorName' => $receivable->conductor?->name,
            'agencyName' => $receivable->agency?->name,
            'departureUuid' => $receivable->departure?->uuid,
            'lineName' => $receivable->departure?->line?->name,
            'scheduledAt' => $receivable->departure?->scheduled_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function serializeRemittance(?OnboardRemittance $remittance): ?array
    {
        if ($remittance === null) {
            return null;
        }

        return [
            ...OnboardRemittanceResource::make($remittance)->resolve(),
            'allocations' => $remittance->allocations
                ->map(fn ($allocation): array => [
                    'amount' => (int) $allocation->amount,
                    'receivable_uuid' => $allocation->receivable?->uuid,
                    'payment_uuid' => $allocation->receivable?->payment?->uuid,
                    'reservation_reference' => $allocation->receivable?->payment?->reservation?->reference,
                ])
                ->values()
                ->all(),
        ];
    }
}
