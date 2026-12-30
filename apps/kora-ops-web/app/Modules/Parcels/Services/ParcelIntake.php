<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Contracts\PassengerIdentityResolver;
use App\Modules\Parcels\Data\ParcelInspectionCategory;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ParcelIntake
{
    public function __construct(
        private ParcelAccess $access,
        private ParcelPricing $pricing,
        private ParcelRouting $routing,
        private ParcelReference $reference,
        private PassengerIdentityResolver $identity,
        private ParcelZoneResolver $zones,
    ) {}

    /**
     * Resolve the public identifiers of the two deposit locations.
     *
     * @param  array<string, mixed>  $input
     * @return array{deposit: ParcelHub, destination: ParcelHub}
     */
    public function resolve(array $input): array
    {
        $deposit = ParcelHub::query()
            ->where('uuid', (string) ($input['deposit_hub_uuid'] ?? ''))
            ->with('stop')
            ->firstOrFail();
        $destination = ParcelHub::query()
            ->where('uuid', (string) ($input['destination_hub_uuid'] ?? ''))
            ->with('stop')
            ->firstOrFail();

        return ['deposit' => $deposit, 'destination' => $destination];
    }

    /** @param array<string, mixed> $input */
    public function createForDeposit(ParcelHub $depositHub, ParcelHub $destinationHub, User $actor, array $input, bool $counter): Parcel
    {
        return DB::transaction(function () use ($depositHub, $destinationHub, $actor, $input, $counter): Parcel {
            if ($counter) {
                $this->access->atHub($actor, $depositHub, 'parcels.intake');
            } else {
                $this->access->require($actor, 'parcels.customer');
            }

            // Re-read under a shared lock: a stop change in progress must commit before we attach the parcel.
            $locked = ParcelHub::query()->whereKey([$depositHub->id, $destinationHub->id])
                ->orderBy('id')->sharedLock()->get()->keyBy('id');
            $depositHub = $locked->get($depositHub->id);
            $destinationHub = $locked->get($destinationHub->id);
            abort_if($depositHub === null || $destinationHub === null, 409, __('parcels.deposit_unavailable'));

            abort_if($depositHub->isReplaced() || $destinationHub->isReplaced(), 409, __('parcels.deposit_replaced'));
            $this->pricing->ensureLocationsOpen($depositHub, $destinationHub);
            abort_if(! $depositHub->isActive(), 409, __('parcels.deposit_not_open_intake'));
            abort_if(! $destinationHub->isActive(), 409, __('parcels.destination_not_open_intake'));
            $this->routing->assertOperationallyAvailable($depositHub, $destinationHub, (int) $input['weight_grams']);

            $outOfGauge = filter_var($input['is_out_of_gauge'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($outOfGauge) {
                $input['out_of_gauge_items'] = $this->pricing->normalizeOutOfGaugeItems($input['out_of_gauge_items'] ?? null);
            }
            $this->pricing->calculate($depositHub, $destinationHub, (int) $input['weight_grams'], $input);
            $senderPhone = $this->normalize($counter ? (string) ($input['sender_phone'] ?? '') : (string) $actor->phone, 'sender_phone');
            $recipientPhone = $this->normalize((string) $input['recipient_phone'], 'recipient_phone');
            $sender = $counter ? User::query()->where('phone', $senderPhone)->first() : $actor;
            if ($counter && $sender !== null && (! $sender->can('parcels.customer') || ! $this->access->hasVerifiedPhone($sender))) {
                $sender = null;
            }

            $pricingZone = $this->zones->forCountries($depositHub->stop?->country, $destinationHub->stop?->country);

            $fingerprint = $this->fingerprint($depositHub, $destinationHub, $input, $senderPhone, $recipientPhone);
            $attributes = [
                'destination_hub_id' => $destinationHub->id,
                'deposit_hub_id' => $depositHub->id,
                'selling_agency_id' => $depositHub->agency_id,
                'sender_user_id' => $sender?->id,
                'status' => ParcelStatus::Preregistered,
                'sender_name' => $input['sender_name'],
                'sender_phone' => $senderPhone,
                'recipient_name' => $input['recipient_name'],
                'recipient_phone' => $recipientPhone,
                'recipient_phone_hash' => ParcelAccess::phoneHash($recipientPhone),
                'contents' => $input['contents'],
                'declared_grams' => $input['weight_grams'],
                'declared_value' => $input['declared_value'] ?? null,
                'goods_category' => $input['goods_category'] ?? null,
                'pricing_zone' => $pricingZone?->value,
                'is_out_of_gauge' => $outOfGauge,
                'out_of_gauge_item' => $outOfGauge ? (trim((string) ($input['out_of_gauge_item'] ?? '')) ?: $this->outOfGaugeSummary($input['out_of_gauge_items'])) : null,
                'out_of_gauge_items' => $outOfGauge ? $input['out_of_gauge_items'] : null,
                'intake_fingerprint' => $fingerprint,
                'expires_at' => now()->addHours(app(OperationsSettings::class)->parcelIntakeExpiryHours),
            ];

            $idempotencyKey = $input['idempotency_key'] ?? null;
            abort_unless(is_string($idempotencyKey) && $idempotencyKey !== '', 422, __('parcels.idempotency_key_required'));

            $parcel = Parcel::query()->createOrFirst(
                ['idempotency_key' => $idempotencyKey, 'selling_agency_id' => $depositHub->agency_id],
                $attributes,
            );

            if (! $parcel->wasRecentlyCreated) {
                $stored = $parcel->intake_fingerprint;
                abort_unless(is_string($stored) && hash_equals($stored, $fingerprint), 409,
                    __('parcels.intake_idempotency_conflict'));

                return $parcel;
            }

            $this->reference->assign($parcel);
            $parcel->record('preregistered', $actor, $depositHub, channel: $counter ? 'ops' : 'customer');
            $this->routing->recordProposal(
                $parcel,
                $depositHub,
                $destinationHub,
                (int) $input['weight_grams'],
                $actor,
                isset($input['itinerary_departure_uuids']) ? array_values($input['itinerary_departure_uuids']) : null,
            );

            return $parcel;
        });
    }

    /** @param array<string, mixed> $input */
    public function inspect(Parcel $parcel, User $actor, array $input): Parcel
    {
        return DB::transaction(function () use ($parcel, $actor, $input): Parcel {
            $parcel = Parcel::query()
                ->with(['depositHub', 'destinationHub'])
                ->lockForUpdate()
                ->findOrFail($parcel->id);
            $hub = $parcel->depositHub;
            $destination = $parcel->destinationHub;
            abort_if($hub === null || $destination === null, 409, __('parcels.deposit_unavailable'));

            $this->access->atHub($actor, $hub, 'parcels.intake');
            abort_unless(
                in_array($parcel->status, Parcel::COUNTER_RESUMABLE_STATUSES, true) && $parcel->expires_at->isFuture(),
                409,
                __('parcels.parcel_not_open_inspection'),
            );
            abort_unless($hub->isActive(), 409, __('parcels.deposit_not_open_inspection'));
            abort_unless($hub->supports_weighing, 409, __('parcels.deposit_no_scale'));

            $this->pricing->ensureLocationsOpen($hub, $destination);

            $settings = app(OperationsSettings::class);
            $category = ParcelInspectionCategory::from((string) $input['category']);
            $weight = isset($input['weight_grams']) ? (int) $input['weight_grams'] : null;
            $cashValue = (int) ($input['cash_value'] ?? 0);
            $previousWeight = $parcel->weight_grams;
            $previousCategory = $parcel->inspection_category?->value;
            $previousCharge = $parcel->charges()->whereNull('superseded_at')->latest('id')->first();

            $reasonCode = null;
            $reason = trim((string) ($input['reason'] ?? ''));

            if ($category->isForbidden()) {
                $reasonCode = 'forbidden_category';
                $reason = $reason !== '' ? $reason : "Forbidden category: {$category->value}.";
            } elseif ($category->requiresCashDeclaration() && $cashValue > $settings->parcelCashDeclarationThresholdFcfa) {
                $reasonCode = 'cash_threshold_exceeded';
                $reason = $reason !== '' ? $reason : 'Cash value exceeds the allowed transport threshold.';
            } elseif ($weight !== null && $weight > $settings->parcelMaximumWeightGrams) {
                $reasonCode = 'weight_above_limit';
                $reason = $reason !== '' ? $reason : "Weight exceeds the {$settings->parcelMaximumWeightGrams} g operational limit.";
            } elseif ($weight !== null && $weight < $settings->parcelMinimumWeightGrams) {
                $reasonCode = 'weight_below_limit';
                $reason = $reason !== '' ? $reason : "Weight is below the {$settings->parcelMinimumWeightGrams} g operational minimum.";
            }

            if ($reasonCode === null && $weight === null) {
                throw ValidationException::withMessages(['weight_grams' => 'Le poids mesuré est obligatoire pour accepter un colis.']);
            }

            $parcel->charges()->whereNull('superseded_at')->update(['superseded_at' => now()]);

            if ($reasonCode !== null) {
                $parcel->update([
                    'status' => ParcelStatus::Refused,
                    'weight_grams' => $weight ?? $previousWeight,
                    'inspection_category' => $category,
                    'inspection_refusal_reason' => $reason,
                    'inspected_at' => now(),
                    'inspection_hub_id' => $hub->id,
                ]);
                $parcel->record('refused', $actor, $hub, details: [
                    'category' => $category->value,
                    'reason_code' => $reasonCode,
                    'reason' => $reason,
                    'weight_grams' => $weight ?? $previousWeight,
                    'cash_value' => $category->requiresCashDeclaration() ? $cashValue : null,
                    'previous_weight_grams' => $previousWeight,
                    'previous_category' => $previousCategory,
                    'superseded_charge_uuid' => $previousCharge?->uuid,
                    'superseded_charge_total' => $previousCharge?->total,
                ]);

                return $parcel;
            }

            $charge = $parcel->charges()->create($this->pricing->calculate($hub, $destination, $weight, [
                ...$input,
                'declared_value' => $parcel->declared_value,
                'goods_category' => $parcel->goods_category,
                'is_out_of_gauge' => $parcel->is_out_of_gauge,
                'out_of_gauge_items' => $parcel->out_of_gauge_items ?? [],
            ], actor: $actor));
            $parcel->update([
                'status' => ParcelStatus::Weighed,
                'weight_grams' => $weight,
                'inspection_category' => $category,
                'inspection_refusal_reason' => null,
                'inspected_at' => now(),
                'inspection_hub_id' => $hub->id,
            ]);
            $parcel->record('weighed', $actor, $hub, details: [
                'weight_grams' => $weight,
                'category' => $category->value,
                'cash_value' => $category->requiresCashDeclaration() ? $cashValue : null,
                'previous_weight_grams' => $previousWeight,
                'previous_category' => $previousCategory,
                'corrected' => $previousWeight !== null,
                'previous_charge_uuid' => $previousCharge?->uuid,
                'previous_charge_total' => $previousCharge?->total,
                'charge_uuid' => $charge->uuid,
                'charge_total' => $charge->total,
            ]);

            return $parcel;
        });
    }

    public function cancel(Parcel $parcel, User $actor, bool $counter): Parcel
    {
        return DB::transaction(function () use ($parcel, $actor, $counter): Parcel {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            if ($counter) {
                $this->access->atHub($actor, $parcel->depositHub, 'parcels.intake');
            } else {
                abort_unless($parcel->sender_user_id === $actor->id, 404);
            }
            abort_unless(in_array($parcel->status, Parcel::COUNTER_RESUMABLE_STATUSES, true), 409, 'Le colis ne peut pas être annulé dans son statut actuel.');
            $parcel->update(['status' => ParcelStatus::Cancelled]);
            $parcel->record('cancelled', $actor);

            return $parcel;
        });
    }

    /** @param list<array<string, mixed>> $items */
    private function outOfGaugeSummary(array $items): string
    {
        return collect($items)
            ->map(fn (array $item): string => ($item['quantity'] ?? 1).'× '.($item['label'] ?? $item['code'] ?? 'Article'))
            ->implode(', ');
    }

    /** @param array<string, mixed> $input */
    private function fingerprint(ParcelHub $depositHub, ParcelHub $destinationHub, array $input, string $senderPhone, string $recipientPhone): string
    {
        $payload = [
            'deposit_hub_id' => $depositHub->id,
            'destination_hub_id' => $destinationHub->id,
            'sender_name' => trim((string) $input['sender_name']),
            'sender_phone' => $senderPhone,
            'recipient_name' => trim((string) $input['recipient_name']),
            'recipient_phone' => $recipientPhone,
            'contents' => trim((string) $input['contents']),
            'weight_grams' => (int) $input['weight_grams'],
            'declared_value' => $input['declared_value'] ?? null,
            'goods_category' => $input['goods_category'] ?? null,
            'is_out_of_gauge' => filter_var($input['is_out_of_gauge'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'out_of_gauge_item' => $input['out_of_gauge_item'] ?? null,
            'out_of_gauge_items' => $input['out_of_gauge_items'] ?? null,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function normalize(string $phone, string $field): string
    {
        return $this->identity->normalizePhone($phone)
            ?? throw ValidationException::withMessages([$field => 'Numéro de téléphone invalide.']);
    }
}
