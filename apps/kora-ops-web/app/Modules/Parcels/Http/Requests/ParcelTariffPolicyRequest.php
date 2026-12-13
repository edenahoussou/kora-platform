<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Parcels\Http\Requests\Concerns\HasParcelTariffValidationMessages;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates an editable tariff draft without supplying missing values.
 */
class ParcelTariffPolicyRequest extends FormRequest
{
    use HasParcelTariffValidationMessages;

    public function authorize(): bool
    {
        return $this->user()->can('parcels.configure')
            && $this->user()->can('parcels.tariffs');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version_uuid' => ['required', 'uuid', Rule::exists('parcel_tariff_versions', 'uuid')->where('status', ParcelTariffVersionStatus::Draft)],
            'high_value_threshold_fcfa' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'return_amount_fcfa' => ['nullable', 'integer', 'between:1,1000000000'],
            'rules' => ['present', 'array', 'max:500'],
            'rules.*.kind' => ['required', 'string', Rule::in(ParcelTariffRuleKind::values())],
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
            'rules.*.notes' => ['nullable', 'string', 'max:255'],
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

            $weightBands = [];
            $valueBands = [];
            $scopes = [];
            foreach ($rules as $index => $rule) {
                $from = $rule['from_grams'] ?? null;
                $to = $rule['to_grams'] ?? null;
                $kind = $rule['kind'] ?? null;
                if ($kind === ParcelTariffRuleKind::WeightTier->value) {
                    if ($from !== null && $to !== null && (int) $to < (int) $from) {
                        $validator->errors()->add("rules.{$index}.to_grams", __('parcels.tariff_weight_tiers_invalid'));
                    } elseif ($from !== null) {
                        $weightBands[] = [(int) $from, $to === null ? null : (int) $to, $index];
                    }
                }

                if ($kind === ParcelTariffRuleKind::ValueSurcharge->value) {
                    $valueFrom = $rule['from_value_fcfa'] ?? null;
                    $valueTo = $rule['to_value_fcfa'] ?? null;
                    $reference = $rule['basis_points'] ?? null;
                    $minimum = $rule['minimum_basis_points'] ?? 0;
                    $maximum = $rule['maximum_basis_points'] ?? $reference;
                    if ($valueFrom !== null && $valueTo !== null && (int) $valueTo < (int) $valueFrom) {
                        $validator->errors()->add("rules.{$index}.to_value_fcfa", 'La borne supérieure doit être supérieure ou égale à la borne de départ.');
                    }
                    if ($reference !== null && ((int) $minimum > (int) $reference || (int) $reference > (int) $maximum)) {
                        $validator->errors()->add("rules.{$index}.maximum_basis_points", 'Le taux de référence doit se situer entre le minimum et le maximum.');
                    }
                    if ($valueFrom !== null && $reference !== null && ($valueTo === null || (int) $valueTo >= (int) $valueFrom)) {
                        $valueBands[] = [(int) $valueFrom, $valueTo === null ? null : (int) $valueTo, $index];
                    }
                }

                if (in_array($kind, [ParcelTariffRuleKind::ZoneMultiplier->value, ParcelTariffRuleKind::CustomsProvision->value], true)) {
                    $scope = $rule['scope'] ?? null;
                    if ($scope !== null && in_array($scope, $scopes[$kind] ?? [], true)) {
                        $validator->errors()->add("rules.{$index}.scope", 'Cette zone ou cette catégorie est déjà utilisée dans la grille.');
                    } elseif ($scope !== null) {
                        $scopes[$kind][] = $scope;
                    }
                }

                if ($kind === ParcelTariffRuleKind::OutOfGauge->value) {
                    $itemCode = $rule['item_code'] ?? null;
                    $zone = $rule['scope'] ?? null;
                    if (! is_string($itemCode) || $itemCode === '') {
                        $validator->errors()->add("rules.{$index}.item_code", 'Sélectionnez l’article hors gabarit concerné.');
                    } elseif (! ParcelOutOfGaugeItem::query()->where('code', $itemCode)->where('active', true)->exists()) {
                        $validator->errors()->add("rules.{$index}.item_code", 'Cet article hors gabarit n’est plus disponible.');
                    }
                    if (! in_array($zone, ['national', 'A', 'B', 'C'], true)) {
                        $validator->errors()->add("rules.{$index}.scope", 'Sélectionnez la zone de prix de cet article.');
                    }
                    $pair = $itemCode.'|'.$zone;
                    if (is_string($itemCode) && is_string($zone) && in_array($pair, $scopes[$kind] ?? [], true)) {
                        $validator->errors()->add("rules.{$index}.scope", 'Ce couple article et zone est déjà utilisé dans la grille.');
                    } elseif (is_string($itemCode) && is_string($zone)) {
                        $scopes[$kind][] = $pair;
                    }
                }
                if ($kind === ParcelTariffRuleKind::ZoneMultiplier->value
                    && isset($rule['scope'])
                    && ! in_array($rule['scope'], ['A', 'B', 'C'], true)) {
                    $validator->errors()->add("rules.{$index}.scope", 'Sélectionnez une zone disponible.');
                }
                if ($kind === ParcelTariffRuleKind::CustomsProvision->value && isset($rule['scope'])
                    && ! ParcelGoodsCategoryRecord::query()->where('code', $rule['scope'])->where('active', true)->exists()) {
                    $validator->errors()->add("rules.{$index}.scope", 'Cette catégorie de biens n’est plus disponible.');
                }
            }

            foreach ([
                ['bands' => $weightBands, 'label' => 'poids', 'from_key' => 'from_grams', 'to_key' => 'to_grams'],
                ['bands' => $valueBands, 'label' => 'valeur', 'from_key' => 'from_value_fcfa', 'to_key' => 'to_value_fcfa'],
            ] as $group) {
                usort($group['bands'], static fn (array $left, array $right): int => $left[0] <=> $right[0]);
                foreach ($group['bands'] as $position => [$from, $to, $index]) {
                    $next = $group['bands'][$position + 1] ?? null;
                    if ($next !== null && ($to === null || $next[0] !== $to + 1)) {
                        $validator->errors()->add("rules.{$next[2]}.{$group['from_key']}", "Les tranches de {$group['label']} doivent se suivre sans chevauchement ni trou.");
                    }
                    if ($next !== null && $to === null) {
                        $validator->errors()->add("rules.{$index}.{$group['to_key']}", 'Seule la dernière tranche peut être sans limite supérieure.');
                    }
                }
            }
        }];
    }
}
