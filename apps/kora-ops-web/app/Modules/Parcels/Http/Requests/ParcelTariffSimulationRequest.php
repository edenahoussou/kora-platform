<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Http\Requests\Concerns\HasParcelTariffValidationMessages;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ParcelTariffSimulationRequest extends FormRequest
{
    use HasParcelTariffValidationMessages;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('parcels.view');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'version_uuid' => ['nullable', 'uuid', Rule::exists('parcel_tariff_versions', 'uuid')],
            'weight_grams' => [Rule::requiredIf(! $this->boolean('is_out_of_gauge')), 'nullable', 'integer', 'min:1', 'max:1000000'],
            'is_out_of_gauge' => ['sometimes', 'boolean'],
            'out_of_gauge_items' => ['sometimes', 'array', 'max:20'],
            'out_of_gauge_items.*' => ['array:code,quantity'],
            'out_of_gauge_items.*.code' => ['required', 'string', 'max:32', 'distinct', Rule::exists('parcel_out_of_gauge_items', 'code')],
            'out_of_gauge_items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'zone' => ['required', 'string', Rule::in(['national', 'A', 'B', 'C'])],
            'declared_value' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'goods_category' => ['nullable', 'string', 'max:32'],
            'surcharge_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'high_value_threshold_fcfa' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'rules' => ['sometimes', 'array', 'max:500'],
            'rules.*.kind' => ['required_with:rules', 'string', Rule::in(ParcelTariffRuleKind::values())],
            'rules.*.scope' => ['nullable', 'string', 'max:32'],
            'rules.*.item_code' => ['nullable', 'string', 'max:32'],
            'rules.*.from_grams' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'rules.*.to_grams' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'rules.*.from_value_fcfa' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'rules.*.to_value_fcfa' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'rules.*.amount_fcfa' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'rules.*.basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'rules.*.minimum_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'rules.*.maximum_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'rules.*.multiplier' => ['nullable', 'numeric', 'min:1', 'max:10'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->input('zone') !== 'national' && (int) $this->input('declared_value') > 0) {
                $code = $this->input('goods_category');
                if (! is_string($code) || ! ParcelGoodsCategoryRecord::query()->where('code', $code)->exists()) {
                    $validator->errors()->add('goods_category', 'Sélectionnez une catégorie de biens enregistrée.');
                }
            }
        }];
    }
}
