<?php

namespace Database\Seeders;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ParcelTariffV2Seeder extends Seeder
{
    private const VERSION_NUMBER = 2;

    private const HIGH_VALUE_THRESHOLD_FCFA = 300_000;

    /** @var array<string, string> */
    private const LEGACY_CATEGORY_LABELS = [
        'staple_food' => 'Denrées de base',
        'personal_goods' => 'Effets personnels',
        'electronics_valuables' => 'Électronique et objets de valeur',
    ];

    /** @var list<array{from_grams:int, to_grams:?int, amount_fcfa:?int}> */
    private const WEIGHT_TIERS = [
        ['from_grams' => 1, 'to_grams' => 5_000, 'amount_fcfa' => 1_500],
        ['from_grams' => 5_001, 'to_grams' => 15_000, 'amount_fcfa' => 3_000],
        ['from_grams' => 15_001, 'to_grams' => 25_000, 'amount_fcfa' => 5_000],
        ['from_grams' => 25_001, 'to_grams' => 30_000, 'amount_fcfa' => 6_000],
    ];

    /** @var list<array{from_value_fcfa:int, to_value_fcfa:?int, basis_points:?int, minimum_basis_points:?int, maximum_basis_points:?int}> */
    private const VALUE_TIERS = [
        ['from_value_fcfa' => 0, 'to_value_fcfa' => 10_000, 'basis_points' => 0, 'minimum_basis_points' => 0, 'maximum_basis_points' => 0],
        ['from_value_fcfa' => 10_001, 'to_value_fcfa' => 150_000, 'basis_points' => 200, 'minimum_basis_points' => null, 'maximum_basis_points' => null],
        ['from_value_fcfa' => 150_001, 'to_value_fcfa' => 300_000, 'basis_points' => 300, 'minimum_basis_points' => null, 'maximum_basis_points' => null],
        ['from_value_fcfa' => 300_001, 'to_value_fcfa' => null, 'basis_points' => 500, 'minimum_basis_points' => null, 'maximum_basis_points' => null],
    ];

    /** @var list<array{code:string, label:string, basis_points:int}> */
    private const CUSTOMS_CATEGORIES = [
        ['code' => 'staple_food', 'label' => 'Denrées alimentaires et biens de première nécessité', 'basis_points' => 1_500],
        ['code' => 'personal_goods', 'label' => 'Effets personnels et biens courants', 'basis_points' => 2_500],
        ['code' => 'electronics_valuables', 'label' => 'Électronique, biens de valeur et pièces détachées', 'basis_points' => 5_000],
    ];

    /** @var array<string, float> */
    private const ZONE_MULTIPLIERS = [
        'A' => 1.10,
        'B' => 1.20,
        'C' => 1.30,
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::CUSTOMS_CATEGORIES as $category) {
                $record = ParcelGoodsCategoryRecord::query()->firstOrCreate(
                    ['code' => $category['code']],
                    [
                        'uuid' => (string) Str::uuid(),
                        'label' => $category['label'],
                        'active' => true,
                    ],
                );

                if ($record->label === self::LEGACY_CATEGORY_LABELS[$category['code']]) {
                    $record->label = $category['label'];
                    $record->save();
                }
            }

            $version = ParcelTariffVersion::query()->firstOrCreate(
                ['version_number' => self::VERSION_NUMBER],
                [
                    'uuid' => (string) Str::uuid(),
                    'status' => 'draft',
                    'high_value_threshold_fcfa' => self::HIGH_VALUE_THRESHOLD_FCFA,
                ],
            );

            if (! $version->wasRecentlyCreated) {
                $this->command?->info('La version tarifaire 2 existe déjà; ses paramètres ont été conservés.');

                return;
            }

            foreach (self::WEIGHT_TIERS as $tier) {
                $this->createRule($version, ParcelTariffRuleKind::WeightTier, $tier);
            }

            foreach (self::ZONE_MULTIPLIERS as $zone => $multiplier) {
                $this->createRule($version, ParcelTariffRuleKind::ZoneMultiplier, [
                    'scope' => $zone,
                    'multiplier' => $multiplier,
                ]);
            }

            foreach (self::VALUE_TIERS as $tier) {
                $this->createRule($version, ParcelTariffRuleKind::ValueSurcharge, $tier);
            }

            foreach (self::CUSTOMS_CATEGORIES as $category) {
                $this->createRule($version, ParcelTariffRuleKind::CustomsProvision, [
                    'scope' => $category['code'],
                    'basis_points' => $category['basis_points'],
                ]);
            }

            $this->command?->info('La grille tarifaire initiale est prête en brouillon. Complétez les champs encore indéfinis avant publication.');
        });
    }

    /** @param array<string, mixed> $attributes */
    private function createRule(ParcelTariffVersion $version, ParcelTariffRuleKind $kind, array $attributes): void
    {
        $version->rules()->create([
            ...$attributes,
            'uuid' => (string) Str::uuid(),
            'kind' => $kind,
            'active' => true,
        ]);
    }
}
