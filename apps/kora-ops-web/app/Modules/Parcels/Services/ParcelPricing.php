<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\DynamicPricing\Data\TaxRuleStatus;
use App\Modules\DynamicPricing\Data\TaxServiceType;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Data\AgencyStatus;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Illuminate\Validation\ValidationException;

class ParcelPricing
{
    public function __construct(
        private readonly GeneralSettings $settings,
        private readonly ParcelTariffCalculator $calculator,
        private readonly ParcelZoneResolver $zones,
        private readonly IntegrationsSettings $integrations,
    ) {}

    public function ensureLocationsOpen(ParcelHub $origin, ParcelHub $destination): void
    {
        foreach ([$origin, $destination] as $hub) {
            abort_unless($hub->isActive() && $hub->agency?->status === AgencyStatus::Active, 409, 'Le lieu de dépôt ou de destination est fermé.');
        }
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function calculate(ParcelHub $origin, ParcelHub $destination, int $grams, array $input = [], bool $return = false, ?User $actor = null): array
    {
        $version = ParcelTariffVersion::effective();
        abort_unless($version instanceof ParcelTariffVersion, 409, 'Aucune grille Colis publiée n’est en vigueur.');
        $originCountry = strtoupper(trim((string) $origin->stop?->country));
        $destinationCountry = strtoupper(trim((string) $destination->stop?->country));

        if ($return) {
            abort_if($version->return_amount_fcfa === null, 409, 'Renseignez un forfait retour dans une grille tarifaire publiée avant l’encaissement.');
            $result = [
                'status' => 'complete',
                'total' => $version->return_amount_fcfa,
                'components' => ['return' => $version->return_amount_fcfa],
            ];
        } else {
            $zone = $originCountry !== '' && $originCountry === $destinationCountry
                ? 'national'
                : $this->zones->forCountries($originCountry, $destinationCountry)?->value;
            abort_if($zone === null, 409, 'La grille ne couvre pas les pays de ce trajet.');
            $isOutOfGauge = filter_var($input['is_out_of_gauge'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isOutOfGauge) {
                $input['out_of_gauge_items'] = $this->normalizeOutOfGaugeItems($input['out_of_gauge_items'] ?? null);
            }
            $result = $this->calculator->simulate($version, [
                'weight_grams' => $grams,
                'zone' => $zone,
                'declared_value' => (int) ($input['declared_value'] ?? 0),
                'goods_category' => $input['goods_category'] ?? null,
                'surcharge_basis_points' => isset($input['surcharge_basis_points']) ? (int) $input['surcharge_basis_points'] : null,
                'is_out_of_gauge' => $isOutOfGauge,
                'out_of_gauge_items' => $input['out_of_gauge_items'] ?? [],
            ]);
            $pricedResultItems = $result['out_of_gauge_items'] ?? null;
            if ($isOutOfGauge && is_array($pricedResultItems)) {
                $pricedLines = collect($pricedResultItems)->keyBy('code');
                $result['out_of_gauge_items'] = collect($input['out_of_gauge_items'])
                    ->groupBy('code')
                    ->map(function ($items, string $code) use ($pricedLines): array {
                        $first = $items->first();
                        $priced = $pricedLines->get($code, []);

                        return [
                            ...$first,
                            'quantity' => (int) $items->sum('quantity'),
                            'unit_price_fcfa' => $priced['unit_price_fcfa'] ?? null,
                            'total_fcfa' => $priced['total_fcfa'] ?? null,
                        ];
                    })->values()->all();
            }
            if ($result['status'] === 'incomplete') {
                throw ValidationException::withMessages(['tariff' => $result['missing']]);
            }
        }

        if ($actor !== null) {
            abort_if($result['exceeds_configured_maximum'] ?? false, 422, 'Le taux dépasse le plafond de la grille.');
            if ($result['status'] === 'approval_required') {
                abort_unless(
                    $actor->hasRole(SystemRole::AgencyManager->value) && $actor->agency_id === $origin->agency_id
                    && filter_var($input['approve_tariff'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    409,
                    'Le responsable de l’agence doit valider ce tarif depuis la pesée.',
                );
                $result['approval'] = ['actor_id' => $actor->id, 'approved_at' => now()->toIso8601String()];
            }
            if (isset($input['surcharge_basis_points']) && $result['rates']['value_reference_basis_points'] !== (int) $input['surcharge_basis_points']) {
                $reason = trim((string) ($input['tariff_reason'] ?? ''));
                if ($reason === '') {
                    throw ValidationException::withMessages(['tariff_reason' => 'Indiquez le motif de modification de la majoration.']);
                }
                $result['surcharge_reason'] = $reason;
            }
            abort_if(($result['components']['customs_provision'] ?? 0) > 0, 409, 'La ventilation fiscale de la provision douanière doit être validée avant encaissement.');
        }

        $totalTtc = (int) $result['total'];
        $provision = (int) ($result['components']['customs_provision'] ?? 0);
        $country = strtoupper(trim((string) $origin->agency?->country));
        $fiscalCountry = strtoupper(trim($this->integrations->emecfCountry));
        abort_if($fiscalCountry === '', 409, __('parcels.no_fiscal_country'));
        abort_unless($country === $fiscalCountry, 409, __('parcels.fiscal_provider_unsupported'));
        $rule = $this->taxRule($country);
        $taxRate = (float) $rule->tax_rate;
        $group = match ($taxRate) {
            0.0 => 'A',
            18.0 => 'B',
            default => abort(409, 'La règle fiscale Colis utilise un taux non pris en charge.'),
        };
        $net = $provision > 0 ? null : (int) round($totalTtc * 100 / (100 + $taxRate), 0, PHP_ROUND_HALF_UP);
        unset($result['estimated'], $result['charge_created']);

        return [
            'tariff_version_id' => $version->id,
            'tariff_uuid' => $version->uuid,
            'tariff_version' => $version->version_number,
            'pricing_snapshot' => [
                ...$result,
                'weight_grams' => $grams,
                'declared_value' => (int) ($input['declared_value'] ?? 0),
                'goods_category' => $input['goods_category'] ?? null,
                'is_out_of_gauge' => filter_var($input['is_out_of_gauge'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'origin_country' => $originCountry,
                'destination_country' => $destinationCountry,
            ],
            'tax_rule_id' => $rule->id,
            'weight_grams' => $grams,
            'currency' => $this->settings->currency,
            'total' => $totalTtc,
            'net' => $net,
            'tax' => $net === null ? null : $totalTtc - $net,
            'tax_code' => $rule->tax_code,
            'tax_rate' => (string) $rule->tax_rate,
            'fiscal_group' => $group,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function normalizeOutOfGaugeItems(mixed $items): array
    {
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages(['out_of_gauge_items' => 'Sélectionnez au moins un article du catalogue hors gabarit.']);
        }

        $normalized = collect($items)
            ->filter(fn (mixed $item): bool => is_array($item) && isset($item['code']))
            ->map(fn (array $item): array => [
                'code' => strtoupper(trim((string) $item['code'])),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'registration_number' => trim((string) ($item['registration_number'] ?? '')) ?: null,
                'fuel_drained' => filter_var($item['fuel_drained'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ])->values();
        $catalogue = ParcelOutOfGaugeItem::query()
            ->where('active', true)
            ->whereIn('code', $normalized->pluck('code')->unique()->all())
            ->get()
            ->keyBy('code');
        $errors = [];

        foreach ($normalized as $index => $item) {
            $catalogueItem = $catalogue->get($item['code']);
            if (! $catalogueItem instanceof ParcelOutOfGaugeItem) {
                $errors["out_of_gauge_items.{$index}.code"] = 'Cet article n’est pas disponible dans le catalogue hors gabarit actif.';

                continue;
            }
            if ($item['quantity'] < 1 || $item['quantity'] > 99) {
                $errors["out_of_gauge_items.{$index}.quantity"] = 'La quantité doit être comprise entre 1 et 99.';
            }
            if ($catalogueItem->requires_registration_number && $item['registration_number'] === null) {
                $errors["out_of_gauge_items.{$index}.registration_number"] = 'Le numéro de carte grise ou de certificat est obligatoire pour cet article.';
            }
            if ($catalogueItem->requires_fuel_drained && ! $item['fuel_drained']) {
                $errors["out_of_gauge_items.{$index}.fuel_drained"] = 'Confirmez que le réservoir est vidangé avant la prise en charge.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return array_values($normalized
            ->map(function (array $item) use ($catalogue): array {
                $catalogueItem = $catalogue->get($item['code']);

                return [
                    ...$item,
                    'label' => $catalogueItem?->label,
                    'handling_label' => $catalogueItem?->handling_label,
                ];
            })->all());
    }

    private function taxRule(string $country): TaxRule
    {
        $today = today($this->settings->timezone)->toDateString();
        $rules = TaxRule::query()
            ->where('service_type', TaxServiceType::Parcel)
            ->where('status', TaxRuleStatus::Active)
            ->whereRaw('UPPER(scope) = ?', [$country])
            ->whereDate('starts_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->limit(2)->get();
        abort_unless($rules->count() === 1, 409, __('parcels.single_tax_rule_required'));

        return $rules->firstOrFail();
    }

    /** @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public function present(array $quote): array
    {
        $quote['components'] = $quote['pricing_snapshot']['components'];
        $quote['out_of_gauge_items'] = $quote['pricing_snapshot']['out_of_gauge_items'] ?? [];
        $quote['rates'] = $quote['pricing_snapshot']['rates'] ?? null;
        $quote['approval_required'] = $quote['pricing_snapshot']['approval_required'] ?? false;
        unset($quote['tariff_version_id'], $quote['tax_rule_id'], $quote['pricing_snapshot']);
        $quote['estimated'] = true;

        return $quote;
    }
}
