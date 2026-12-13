<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ParcelOutOfGaugeItemRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()->can('parcels.configure') && $this->user()->can('parcels.tariffs');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $price = ['nullable', 'integer', 'min:0', 'max:1000000000'];

        return [
            'version_uuid' => ['required', 'uuid', Rule::exists('parcel_tariff_versions', 'uuid')->where('status', ParcelTariffVersionStatus::Draft)],
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9-]*$/', Rule::unique('parcel_out_of_gauge_items')],
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'family' => ['nullable', 'string', 'max:40'],
            'handling_label' => ['nullable', 'string', 'max:160'],
            'requires_registration_number' => ['sometimes', 'boolean'],
            'requires_fuel_drained' => ['sometimes', 'boolean'],
            'prices' => ['present', 'array:national,A,B,C'],
            'prices.national' => $price,
            'prices.A' => $price,
            'prices.B' => $price,
            'prices.C' => $price,
        ];
    }
}
