<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Parcels\Http\Requests\Concerns\HasParcelTariffValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ParcelGoodsCategoryRequest extends FormRequest
{
    use HasParcelTariffValidationMessages;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('parcels.configure') && $this->user()->can('parcels.tariffs');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'version_uuid' => ['required', 'uuid', Rule::exists('parcel_tariff_versions', 'uuid')->where('status', ParcelTariffVersionStatus::Draft)],
            'code' => ['required', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('parcel_goods_categories', 'code')],
            'label' => ['required', 'string', 'min:2', 'max:100'],
            'provision_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
        ];
    }
}
