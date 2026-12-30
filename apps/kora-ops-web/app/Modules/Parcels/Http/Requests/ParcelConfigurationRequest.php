<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ParcelConfigurationRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        if ($this->route()?->getActionMethod() === 'quote') {
            $actor = $this->user();

            return $actor !== null && app(ParcelAccess::class)->canQuote($actor);
        }

        if ($this->route()?->getActionMethod() === 'hub') {
            $uuid = $this->input('hub_uuid');
            $hub = Str::isUuid($uuid) ? ParcelHub::query()->where('uuid', $uuid)->first() : null;

            return $hub !== null
                ? $this->user()?->can('update', $hub) === true
                : $this->user()?->can('create', ParcelHub::class) === true;
        }

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'hub' => [
                'hub_uuid' => ['sometimes', 'uuid'],
                'agency_uuid' => ['nullable', 'uuid', 'required_without:kora_point_uuid', 'prohibits:kora_point_uuid'],
                'kora_point_uuid' => ['nullable', 'uuid', 'required_without:agency_uuid', 'prohibits:agency_uuid'],
                'stop_uuid' => ['required', 'uuid'],
                'enabled' => ['required', 'boolean'],
                'supports_weighing' => ['sometimes', 'boolean'],
                'counter_label' => ['sometimes', 'nullable', 'string', 'max:120'],
                'address' => ['sometimes', 'nullable', 'string', 'max:255'],
                'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
                'hours_weekday' => ['sometimes', 'nullable', 'string', 'max:120'],
                'hours_weekend' => ['sometimes', 'nullable', 'string', 'max:120'],
            ],
            'routing' => [
                'origin_hub_uuid' => ['required', 'uuid'],
                'destination_hub_uuid' => ['required', 'uuid', 'different:origin_hub_uuid'],
                'weight_grams' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            ],
            'quote' => [
                'deposit_hub_uuid' => ['required', 'uuid'],
                'destination_hub_uuid' => ['required', 'uuid', 'different:deposit_hub_uuid'],
                'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
                'declared_value' => ['nullable', 'integer', 'between:0,1000000000'],
                'goods_category' => ['nullable', 'string', 'exists:parcel_goods_categories,code'],
                'is_out_of_gauge' => ['nullable', 'boolean'],
                ...$this->outOfGaugeItemRules(true),
            ],
            'capacity' => [
                'capacity_grams' => ['required', 'integer', 'min:0', 'max:100000000'],
                'authorized_weight_grams' => ['required', 'integer', 'between:1,100000000'],
                'empty_weight_grams' => ['required', 'integer', 'min:1', 'lt:authorized_weight_grams'],
            ],
            default => [],
        };
    }
}
