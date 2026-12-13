<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Settings\Settings\GeneralSettings;
use Illuminate\Support\Collection;

class ParcelTariffCalculator
{
    public function __construct(private readonly GeneralSettings $generalSettings) {}

    /** @param array{weight_grams:int, zone:string, declared_value:int, goods_category:?string, surcharge_basis_points:?int, high_value_threshold_fcfa?:?int, is_out_of_gauge?:bool, out_of_gauge_items?:list<array<string, mixed>>, rules?:?list<array<string, mixed>>} $input
     * @return array<string, mixed>
     */
    public function simulate(ParcelTariffVersion $version, array $input): array
    {
        $rules = isset($input['rules'])
            ? collect($input['rules'])->filter(fn (array $rule): bool => $this->isUsableRule($rule))->values()
            : $version->rules()->where('active', true)->get()->map(fn (ParcelTariffRule $rule): array => $this->normalize($rule));
        $outOfGauge = $input['is_out_of_gauge'] ?? false;
        $weight = $this->matching($rules, ParcelTariffRuleKind::WeightTier, 'from_grams', 'to_grams', $input['weight_grams']);
        $international = $input['zone'] !== 'national';
        $zoneRule = $international && ! $outOfGauge
            ? $rules->first(fn (array $rule): bool => $rule['kind'] === ParcelTariffRuleKind::ZoneMultiplier->value && $rule['scope'] === $input['zone'])
            : null;
        $declaredValue = $input['declared_value'];
        $valueRule = $declaredValue > 0
            ? $this->matching($rules, ParcelTariffRuleKind::ValueSurcharge, 'from_value_fcfa', 'to_value_fcfa', $declaredValue)
            : null;
        $customsRule = $international && $declaredValue > 0 && $input['goods_category'] !== null
            ? $rules->first(fn (array $rule): bool => $rule['kind'] === ParcelTariffRuleKind::CustomsProvision->value && $rule['scope'] === $input['goods_category'])
            : null;

        $missing = [];
        $pricedItems = [];
        if ($outOfGauge) {
            $items = $input['out_of_gauge_items'] ?? [];
            if ($items === []) {
                $missing[] = 'Sélectionnez au moins un article hors gabarit.';
            }
            foreach ($items as $item) {
                $rule = $rules->first(fn (array $rule): bool => $rule['kind'] === ParcelTariffRuleKind::OutOfGauge->value
                    && $rule['item_code'] === $item['code'] && $rule['scope'] === $input['zone']);
                if ($rule === null) {
                    $missing[] = "Tarif hors gabarit manquant pour {$item['code']} ({$input['zone']}) : devis dédié requis.";

                    continue;
                }
                $unitPrice = (int) $rule['amount_fcfa'];
                $quantity = (int) $item['quantity'];
                $pricedItems[] = [
                    'code' => $item['code'],
                    'quantity' => $quantity,
                    'unit_price_fcfa' => $unitPrice,
                    'total_fcfa' => $unitPrice * $quantity,
                ];
            }
        } elseif ($weight === null) {
            $maximumStandardWeight = $rules
                ->filter(fn (array $rule): bool => $rule['kind'] === ParcelTariffRuleKind::WeightTier->value && ($rule['to_grams'] ?? null) !== null)
                ->max('to_grams');

            if ($maximumStandardWeight !== null && $input['weight_grams'] > (int) $maximumStandardWeight) {
                $maximumKilograms = rtrim(rtrim(number_format((int) $maximumStandardWeight / 1000, 3, ',', ' '), '0'), ',');
                $missing[] = "Poids supérieur au maximum standard autorisé de {$maximumKilograms} kg : refuser le colis ou le répartir selon les règles de prise en charge.";
            } else {
                $missing[] = 'Tarif de base manquant pour ce poids';
            }
        }
        if ($international && ! $outOfGauge && $zoneRule === null) {
            $missing[] = "Coefficient de transport pour la zone {$input['zone']}";
        }
        if ($international && $declaredValue === 0) {
            $missing[] = 'Une valeur déclarée supérieure à 0 FCFA est obligatoire pour un colis international';
        }
        if ($declaredValue > 0 && $valueRule === null) {
            $missing[] = 'Taux de majoration pour cette valeur déclarée';
        }
        if ($international && $declaredValue > 0 && $input['goods_category'] === null) {
            $missing[] = 'Catégorie de biens';
        } elseif ($international && $declaredValue > 0 && $customsRule === null) {
            $missing[] = 'Taux de provision douanière pour cette catégorie';
        }

        if ($missing !== []) {
            return [
                'status' => 'incomplete',
                'version_number' => $version->version_number,
                'missing' => $missing,
                'estimated' => true,
                'charge_created' => false,
            ];
        }

        $multiplier = $zoneRule === null ? 1.0 : (float) $zoneRule['multiplier'];
        $transport = $outOfGauge
            ? array_sum(array_column($pricedItems, 'total_fcfa'))
            : $this->roundHalfUp((int) $weight['amount_fcfa'] * $multiplier);
        $referenceRate = $valueRule !== null ? (int) $valueRule['basis_points'] : 0;
        $appliedRate = $input['surcharge_basis_points'] ?? $referenceRate;
        $surcharge = $declaredValue > 0 ? $this->roundHalfUp($declaredValue * $appliedRate / 10000) : 0;
        $customs = $international && $declaredValue > 0
            ? $this->roundHalfUp($declaredValue * (int) $customsRule['basis_points'] / 10000)
            : 0;
        $reasons = [];
        $threshold = $input['high_value_threshold_fcfa'] ?? $version->high_value_threshold_fcfa;
        if ($declaredValue > $threshold) {
            $reasons[] = 'Valeur déclarée au-dessus du seuil de validation';
        }
        if ($valueRule !== null && ($appliedRate > $referenceRate || $appliedRate < (int) ($valueRule['minimum_basis_points'] ?? 0))) {
            $reasons[] = 'Taux de majoration différent des limites applicables';
        }
        $exceedsConfiguredMaximum = $valueRule !== null
            && $valueRule['maximum_basis_points'] !== null
            && $appliedRate > (int) $valueRule['maximum_basis_points'];
        if ($exceedsConfiguredMaximum) {
            $reasons[] = 'Taux supérieur au maximum configuré';
        }

        return [
            'status' => $reasons === [] ? 'complete' : 'approval_required',
            'version_number' => $version->version_number,
            'weight_grams' => $input['weight_grams'],
            'zone' => $input['zone'],
            'currency' => $this->generalSettings->currency,
            ...($outOfGauge ? ['pricing_mode' => 'out_of_gauge', 'out_of_gauge_items' => $pricedItems] : []),
            'components' => [
                'transport' => $transport,
                'value_surcharge' => $surcharge,
                'customs_provision' => $customs,
            ],
            'rates' => [
                'zone_multiplier' => $multiplier,
                'value_reference_basis_points' => $referenceRate,
                'value_applied_basis_points' => $appliedRate,
                'customs_basis_points' => $international && $declaredValue > 0 ? (int) $customsRule['basis_points'] : null,
            ],
            'total' => $transport + $surcharge + $customs,
            'approval_required' => $reasons !== [],
            'approval_reasons' => $reasons,
            'exceeds_configured_maximum' => $exceedsConfiguredMaximum,
            'estimated' => true,
            'charge_created' => false,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rules
     * @return array<string, mixed>|null
     */
    private function matching(Collection $rules, ParcelTariffRuleKind $kind, string $from, string $to, int $value): ?array
    {
        return $rules->first(fn (array $rule): bool => $rule['kind'] === $kind->value
            && $rule[$from] !== null
            && (int) $rule[$from] <= $value
            && (($rule[$to] ?? null) === null || (int) $rule[$to] >= $value));
    }

    /** @return array<string, mixed> */
    private function normalize(ParcelTariffRule $rule): array
    {
        return [
            'kind' => $rule->kind->value,
            'scope' => $rule->scope,
            'item_code' => $rule->item_code,
            'from_grams' => $rule->from_grams,
            'to_grams' => $rule->to_grams,
            'from_value_fcfa' => $rule->from_value_fcfa,
            'to_value_fcfa' => $rule->to_value_fcfa,
            'amount_fcfa' => $rule->amount_fcfa,
            'basis_points' => $rule->basis_points,
            'minimum_basis_points' => $rule->minimum_basis_points,
            'maximum_basis_points' => $rule->maximum_basis_points,
            'multiplier' => $rule->multiplier,
        ];
    }

    /** @param array<string, mixed> $rule */
    private function isUsableRule(array $rule): bool
    {
        return match ($rule['kind'] ?? null) {
            ParcelTariffRuleKind::WeightTier->value => isset($rule['from_grams'], $rule['amount_fcfa']),
            ParcelTariffRuleKind::ZoneMultiplier->value => isset($rule['scope'], $rule['multiplier']),
            ParcelTariffRuleKind::ValueSurcharge->value => isset($rule['from_value_fcfa'], $rule['basis_points']),
            ParcelTariffRuleKind::CustomsProvision->value => isset($rule['scope'], $rule['basis_points']),
            ParcelTariffRuleKind::OutOfGauge->value => isset($rule['scope'], $rule['item_code'], $rule['amount_fcfa']),
            default => false,
        };
    }

    private function roundHalfUp(float $amount): int
    {
        return (int) round($amount, 0, PHP_ROUND_HALF_UP);
    }
}
