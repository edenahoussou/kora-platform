<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edits the editable part of the tariff policy.
 *
 * The payload may be empty of rules on purpose: a decision the lead has not
 * arbitrated simply has no rule, and the policy then reports it as pending.
 * Nothing here fills a gap with a default amount.
 */
class ParcelTariffPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('parcels.configure')
            && $this->user()->can('parcels.tariffs');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'engine_enabled' => ['required', 'boolean'],
            'out_of_gauge_mode' => ['required', 'string', 'in:undecided,included,additional'],
            'arbitration_note' => ['nullable', 'string', 'max:500'],

            'rules' => ['present', 'array', 'max:80'],
            'rules.*.kind' => ['required', 'string', Rule::in(ParcelTariffRuleKind::values())],
            'rules.*.scope' => ['nullable', 'string', 'max:32'],
            'rules.*.from_grams' => ['nullable', 'integer', 'min:1'],
            'rules.*.to_grams' => ['nullable', 'integer', 'min:1'],
            'rules.*.amount_fcfa' => ['nullable', 'integer', 'min:0'],
            'rules.*.basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'rules.*.multiplier' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'rules.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'rules.*.kind.in' => 'Type de règle tarifaire inconnu.',
            'rules.*.amount_fcfa.min' => 'Un montant ne peut pas être négatif.',
            'rules.*.basis_points.max' => __('parcels.tariff_basis_points_invalid'),
            'rules.*.multiplier.min' => __('parcels.tariff_zone_multiplier_invalid'),
            'out_of_gauge_mode.in' => __('parcels.tariff_out_of_gauge_mode_invalid'),
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $rules = $this->input('rules');
            if (! is_array($rules)) {
                return;
            }

            $bands = [];
            foreach ($rules as $index => $rule) {
                $from = $rule['from_grams'] ?? null;
                $to = $rule['to_grams'] ?? null;

                if ($from !== null && $to !== null && (int) $to <= (int) $from) {
                    $validator->errors()->add("rules.{$index}.to_grams", __('parcels.tariff_weight_tiers_invalid'));

                    return;
                }

                if (($rule['kind'] ?? null) === ParcelTariffRuleKind::WeightTier->value && $from !== null && $to !== null) {
                    $bands[] = [(int) $from, (int) $to];
                }
            }

            usort($bands, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $previousTo = null;
            foreach ($bands as [$from, $to]) {
                if ($previousTo !== null && $from !== $previousTo + 1) {
                    $validator->errors()->add('rules', __('parcels.tariff_weight_tiers_invalid'));

                    return;
                }
                $previousTo = $to;
            }
        }];
    }
}
