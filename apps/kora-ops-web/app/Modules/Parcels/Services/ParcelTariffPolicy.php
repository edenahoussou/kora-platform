<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Parcels\Data\ParcelGoodsCategory;
use App\Modules\Parcels\Data\ParcelPricingZone;
use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Settings\ParcelTariffSettings;
use Illuminate\Support\Collection;

/**
 * Reads the editable tariff policy and tells whether it can be used.
 *
 * This class deliberately computes no amount. It exists so the administration
 * screen and the future pricing engine share one definition of "complete": a
 * decision the lead has not arbitrated has no rule row, and a policy missing a
 * row is reported as not ready instead of being read as zero.
 */
class ParcelTariffPolicy
{
    public function __construct(private readonly ParcelTariffSettings $settings) {}

    /**
     * Decisions still pending, each with the arbitration it depends on.
     *
     * @return list<array{key: string, label: string, decision: string}>
     */
    public function pending(): array
    {
        $rules = $this->activeRules();
        $pending = [];

        if (! $rules->has(ParcelTariffRuleKind::WeightTier->value)) {
            $pending[] = [
                'key' => 'weight_tiers',
                'label' => __('parcels.tariff_rule_weight_tier'),
                'decision' => 'Grille de poids national (§III)',
            ];
        }

        $zoneScopes = $rules->get(ParcelTariffRuleKind::ZoneMultiplier->value, collect())->pluck('scope')->all();
        $missingZones = array_values(array_diff(ParcelPricingZone::values(), $zoneScopes));
        if ($missingZones !== []) {
            $pending[] = [
                'key' => 'zone_multipliers',
                'label' => __('parcels.tariff_rule_zone_multiplier'),
                'decision' => 'B — Zone '.implode(', ', $missingZones).' : ×1,3 (tableau) ou ×2,0 (exemple Abidjan)',
            ];
        }

        if (! $rules->has(ParcelTariffRuleKind::ValueSurcharge->value)) {
            $pending[] = [
                'key' => 'value_surcharge',
                'label' => __('parcels.tariff_rule_value_surcharge'),
                'decision' => 'Majoration sur valeur déclarée (§III)',
            ];
        }

        $customsScopes = $rules->get(ParcelTariffRuleKind::CustomsProvision->value, collect())->pluck('scope')->all();
        if (array_diff(ParcelGoodsCategory::values(), $customsScopes) !== []) {
            $pending[] = [
                'key' => 'customs_provision',
                'label' => __('parcels.tariff_rule_customs_provision'),
                'decision' => 'A — Provision douane : 15–50 % (texte), 10 % (tableau) ou 50 %/15 % (exemples)',
            ];
        }

        if (! in_array($this->settings->outOfGaugeMode, ['included', 'additional'], true)) {
            $pending[] = [
                'key' => 'out_of_gauge_mode',
                'label' => __('parcels.tariff_rule_out_of_gauge'),
                'decision' => 'D — Hors gabarit : douane incluse ou en sus',
            ];
        } elseif ($this->settings->outOfGaugeMode === 'additional') {
            $outScopes = $rules->get(ParcelTariffRuleKind::OutOfGauge->value, collect())->pluck('scope')->all();
            if (array_diff(['national', 'A', 'B', 'C'], $outScopes) !== []) {
                $pending[] = [
                    'key' => 'out_of_gauge_rates',
                    'label' => __('parcels.tariff_rule_out_of_gauge'),
                    'decision' => 'D — Tarif hors gabarit à la pièce, par bande',
                ];
            }
        }

        return $pending;
    }

    public function ready(): bool
    {
        return $this->settings->engineEnabled && $this->pending() === [];
    }

    /**
     * Guard for the pricing engine. Until the policy is arbitrated and switched
     * on, no parcel amount may be derived from it.
     */
    public function assertOperational(): void
    {
        if ($this->ready()) {
            return;
        }

        abort(409, __('parcels.tariff_policy_incomplete'));
    }

    /**
     * Shape handed to the administration screen: the rules by kind, plus what
     * is still missing so the form shows "à arbitrer" instead of a zero.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $rules = $this->activeRules();

        return [
            'engine_enabled' => $this->settings->engineEnabled,
            'out_of_gauge_mode' => $this->settings->outOfGaugeMode,
            'arbitration_note' => $this->settings->arbitrationNote,
            'rules' => collect(ParcelTariffRuleKind::values())
                ->mapWithKeys(fn (string $kind): array => [
                    $kind => $rules->get($kind, collect())
                        ->map(fn (ParcelTariffRule $rule): array => [
                            'scope' => $rule->scope,
                            'from_grams' => $rule->from_grams,
                            'to_grams' => $rule->to_grams,
                            'amount_fcfa' => $rule->amount_fcfa,
                            'basis_points' => $rule->basis_points,
                            'multiplier' => $rule->multiplier,
                            'notes' => $rule->notes,
                        ])->values()->all(),
                ])->all(),
            'ready' => $this->ready(),
            'pending' => $this->pending(),
            'catalogue' => $this->catalogue(),
        ];
    }

    /**
     * Scopes the screen must offer, so a band or a category is never silently
     * skipped when the policy is filled in.
     *
     * @return array<string, mixed>
     */
    public function catalogue(): array
    {
        return [
            'kinds' => collect(ParcelTariffRuleKind::cases())
                ->mapWithKeys(fn (ParcelTariffRuleKind $kind): array => [$kind->value => $kind->label()])
                ->all(),
            'zones' => ParcelPricingZone::values(),
            'goods_categories' => collect(ParcelGoodsCategory::cases())
                ->mapWithKeys(fn (ParcelGoodsCategory $category): array => [$category->value => $category->label()])
                ->all(),
            'out_of_gauge_scopes' => ['national', ...ParcelPricingZone::values()],
            'out_of_gauge_modes' => [
                'undecided' => __('parcels.tariff_out_of_gauge_undecided'),
                'included' => __('parcels.tariff_out_of_gauge_included'),
                'additional' => __('parcels.tariff_out_of_gauge_additional'),
            ],
        ];
    }

    /** @return Collection<int|string, Collection<int, ParcelTariffRule>> */
    private function activeRules(): Collection
    {
        return ParcelTariffRule::query()
            ->where('active', true)
            ->orderBy('kind')
            ->orderBy('from_grams')
            ->orderBy('scope')
            ->get()
            ->toBase()
            ->groupBy(fn (ParcelTariffRule $rule): string => $rule->kind->value);
    }
}
