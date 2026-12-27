<?php

namespace App\Modules\Parcels\Actions;

use App\Models\User;
use App\Modules\Parcels\Data\ParcelInspectionCategory;
use App\Modules\Parcels\Exceptions\ParcelPaymentException;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelPayments;
use App\Modules\Parcels\Services\ParcelTransport;
use App\Modules\Settings\Settings\GeneralSettings;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DirectCounterSaleAction
{
    public function __construct(
        private readonly ParcelAccess $access,
        private readonly ParcelIntake $intake,
        private readonly ParcelPayments $payments,
        private readonly ParcelTransport $transport,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function execute(User $actor, array $data): array
    {
        abort_if($actor->agency_id === null, 403, 'L’encaissement nécessite un profil de guichet rattaché à une agence.');

        /** @var array<string, mixed> $result */
        $result = DB::transaction(function () use ($actor, $data): array {
            $depositHub = ParcelHub::query()->where('uuid', $data['deposit_hub_uuid'])->firstOrFail();
            $destinationHub = ParcelHub::query()->where('uuid', $data['destination_hub_uuid'])->firstOrFail();
            $this->access->atHub($actor, $depositHub, 'parcels.intake');

            $preregUuid = $data['preregistered_parcel_uuid'] ?? null;
            if (is_string($preregUuid) && $preregUuid !== '') {
                $parcel = Parcel::query()->where('deposit_hub_id', $depositHub->id)->where('uuid', $preregUuid)->lockForUpdate()->firstOrFail();
                abort_unless($parcel->canResumeAtCounter(), 409, 'Ce pré-enregistrement ne peut plus être traité.');
                abort_unless($parcel->destination_hub_id === $destinationHub->id, 409, 'La destination doit correspondre au pré-enregistrement.');
            } else {
                $intakeInput = [
                    'idempotency_key' => $data['idempotency_key'],
                    'deposit_hub_uuid' => $depositHub->uuid,
                    'destination_hub_uuid' => $destinationHub->uuid,
                    'weight_grams' => $data['weight_grams'],
                    'sender_name' => $data['sender_name'],
                    'sender_phone' => $data['sender_phone'],
                    'recipient_name' => $data['recipient_name'],
                    'recipient_phone' => $data['recipient_phone'],
                    'contents' => $data['contents'] ?? 'Colis guichet standard',
                    'declared_value' => $data['declared_value'] ?? 0,
                    'goods_category' => $data['goods_category'] ?? null,
                    'is_out_of_gauge' => $data['is_out_of_gauge'] ?? false,
                    'out_of_gauge_items' => $data['out_of_gauge_items'] ?? null,
                    'itinerary_departure_uuids' => $data['itinerary_departure_uuids'] ?? null,
                ];
                $parcel = $this->intake->createForDeposit($depositHub, $destinationHub, $actor, $intakeInput, true);
            }

            $inspectInput = [
                'category' => ParcelInspectionCategory::Allowed->value,
                'weight_grams' => (int) $data['weight_grams'],
                'declared_value' => (int) ($data['declared_value'] ?? 0),
                'goods_category' => $data['goods_category'] ?? null,
                'out_of_gauge_items' => $data['out_of_gauge_items'] ?? null,
                'surcharge_basis_points' => isset($data['surcharge_basis_points']) ? (int) $data['surcharge_basis_points'] : null,
                'tariff_reason' => $data['tariff_reason'] ?? null,
                'approve_tariff' => (bool) ($data['approve_tariff'] ?? false),
            ];
            $parcel = $this->intake->inspect($parcel, $actor, $inspectInput);

            $charge = $parcel->charges()->whereNull('superseded_at')->latest('id')->first();
            if ($charge === null) {
                throw ParcelPaymentException::parcelNoCollectibleQuote();
            }

            $paymentInput = [
                'idempotency_key' => $data['idempotency_key'].'-pay',
                'method' => $data['payment_method'],
                'amount' => (int) $charge->total,
                'cash_received_amount' => (int) ($data['cash_received_amount'] ?? $charge->total),
                'agency_payment_account_uuid' => $data['agency_payment_account_uuid'] ?? null,
                'provider_reference' => $data['provider_reference'] ?? null,
                'mobile_money_network' => $data['mobile_money_network'] ?? null,
                'depositor_name' => $data['depositor_name'] ?? null,
                'payer_name' => $data['sender_name'],
                'payer_phone' => $data['sender_phone'],
                'registration_details' => [
                    'security_declaration' => true,
                    'sender_notify' => (bool) ($data['sender_notify'] ?? true),
                    'recipient_notify' => (bool) ($data['recipient_notify'] ?? true),
                ],
            ];
            $payment = $this->payments->pay($parcel, $actor, $paymentInput, true);

            $parcel = $this->transport->ready($parcel->refresh(), $actor);

            $departureUuids = $data['itinerary_departure_uuids'] ?? null;
            $freeDeposit = (bool) ($data['free_deposit'] ?? false);

            $assignmentWarning = null;

            if (! $freeDeposit && is_array($departureUuids) && $departureUuids !== []) {
                try {
                    $parcel = $this->transport->assignAtCounter($parcel, array_values($departureUuids), $actor);
                } catch (HttpException $exception) {
                    // Le client a payé : un car plein ou sans capacité réglée
                    // n'annule pas la vente, mais l'agent doit le savoir.
                    if ($exception->getStatusCode() !== 409) {
                        throw $exception;
                    }

                    $assignmentWarning = $exception->getMessage() ?: __('parcels.no_departure_in_horizon');
                    $parcel = $parcel->refresh();
                }
            }

            $parcel->load([
                'depositHub.agency',
                'destinationHub.agency',
                'charges.settledPayment',
                'assignments.departure.line',
                'assignments.departure.bus',
            ]);

            return [
                'parcel' => [
                    'uuid' => $parcel->uuid,
                    'reference' => $parcel->reference,
                    'status' => $parcel->status->value,
                    'sender_name' => $parcel->sender_name,
                    'sender_phone' => $parcel->sender_phone,
                    'recipient_name' => $parcel->recipient_name,
                    'recipient_phone' => $parcel->recipient_phone,
                    'weight_grams' => $parcel->weight_grams,
                    'declared_value' => $parcel->declared_value,
                    'is_out_of_gauge' => (bool) $parcel->is_out_of_gauge,
                    'out_of_gauge_items' => $parcel->out_of_gauge_items ?? [],
                    'origin_city' => $depositHub->stop->city ?? $depositHub->agency->city,
                    'destination_city' => $destinationHub->stop->city ?? $destinationHub->agency->city,
                    'deposit_hub_name' => $depositHub->stop->name ?? $depositHub->displayName(),
                    'destination_hub_name' => $destinationHub->stop->name ?? $destinationHub->displayName(),
                ],
                'assignment_warning' => $assignmentWarning,
                'quote' => [
                    'total' => (int) $charge->total,
                    'net' => (int) ($charge->net ?? 0),
                    'tax' => (int) ($charge->tax ?? 0),
                    'currency' => app(GeneralSettings::class)->currency,
                    'components' => $charge->pricing_snapshot['components'] ?? [],
                    'out_of_gauge_items' => $charge->pricing_snapshot['out_of_gauge_items'] ?? [],
                ],
                'payment' => [
                    'uuid' => $payment->uuid,
                    'method' => $payment->method?->value,
                    'amount' => $payment->amount,
                    'cash_received_amount' => $data['cash_received_amount'] ?? $payment->amount,
                    'change_amount' => max(0, (int) ($data['cash_received_amount'] ?? $payment->amount) - (int) $payment->amount),
                ],
                'documents' => [
                    'tracking_url' => route('api.v1.parcels.tracking', ['reference' => $parcel->reference]),
                    'label_url' => route('parcels.label.show', ['parcel' => $parcel->uuid]),
                    'label_pdf_url' => route('parcels.label.pdf', ['parcel' => $parcel->uuid]),
                    'thermal_receipt_url' => route('parcels.receipt.thermal', ['parcel' => $parcel->uuid]),
                    'receipt_url' => route('parcels.data.receipt', ['parcel' => $parcel->uuid]),
                ],
            ];
        });

        return $result;
    }
}
