<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DirectCounterSaleRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        return $this->user()?->can('parcels.intake') ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'deposit_hub_uuid' => ['required', 'uuid', 'exists:parcel_hubs,uuid'],
            'destination_hub_uuid' => ['required', 'uuid', 'different:deposit_hub_uuid', 'exists:parcel_hubs,uuid'],
            'pickup_point_hub_uuid' => ['nullable', 'uuid', 'exists:parcel_hubs,uuid'],
            'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
            'depositor_name' => ['nullable', 'string', 'max:120'],
            'sender_name' => ['required', 'string', 'max:120', 'regex:/\p{L}/u'],
            'sender_phone' => ['required', 'string', 'max:32'],
            'sender_notify' => ['nullable', 'boolean'],
            'recipient_name' => ['required', 'string', 'max:120', 'regex:/\p{L}/u'],
            'recipient_phone' => ['required', 'string', 'max:32'],
            'recipient_notify' => ['nullable', 'boolean'],
            'contents' => ['nullable', 'string', 'max:500'],
            'declared_value' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'goods_category' => ['nullable', 'string', Rule::exists('parcel_goods_categories', 'code')->where('active', true)],
            'dimensions' => ['nullable', 'string', 'max:120'],
            'is_out_of_gauge' => ['nullable', 'boolean'],
            ...$this->outOfGaugeItemRules(true),
            'security_declaration' => ['required', 'boolean', 'accepted'],
            'surcharge_basis_points' => ['nullable', 'integer', 'between:0,10000'],
            'tariff_reason' => ['nullable', 'string', 'min:3', 'max:500'],
            'approve_tariff' => ['nullable', 'boolean'],
            'itinerary_departure_uuids' => ['nullable', 'array', 'min:1', 'max:10'],
            'itinerary_departure_uuids.*' => ['required', 'uuid', 'distinct', 'exists:departures,uuid'],
            'free_deposit' => ['nullable', 'boolean'],
            'payment_method' => ['required', Rule::in(['cash', 'mobile_money'])],
            'cash_received_amount' => ['nullable', 'integer', 'min:1'],
            'agency_payment_account_uuid' => ['nullable', 'uuid', 'exists:agency_payment_accounts,uuid'],
            'provider_reference' => ['nullable', 'string', 'max:128'],
            'mobile_money_network' => ['nullable', 'string', 'max:32'],
            'preregistered_parcel_uuid' => ['nullable', 'uuid', 'exists:parcels,uuid'],
        ];
    }
}
