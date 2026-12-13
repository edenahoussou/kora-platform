<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ParcelTariffVersionManager
{
    /** @return array<string, mixed> */
    public function describe(?string $selectedUuid = null): array
    {
        $this->ensureDraft();
        $versions = ParcelTariffVersion::query()->latest('version_number')->limit(30)->get();
        $activeVersion = ParcelTariffVersion::effective();

        if ($activeVersion instanceof ParcelTariffVersion && ! $versions->contains('id', $activeVersion->id)) {
            $versions->push($activeVersion);
        }

        $selected = $selectedUuid === null
            ? $activeVersion ?? $versions->first(fn (ParcelTariffVersion $version): bool => $version->status === ParcelTariffVersionStatus::Draft) ?? $versions->first()
            : $versions->firstWhere('uuid', $selectedUuid);

        abort_unless($selected instanceof ParcelTariffVersion, 404);

        $rules = $selected->rules()->where('active', true)->orderBy('kind')->orderBy('from_grams')->orderBy('from_value_fcfa')->orderBy('scope')->get();
        $activeCategoryCodes = ParcelGoodsCategoryRecord::query()->where('active', true)->pluck('code')->all();
        $activeItemCodes = ParcelOutOfGaugeItem::query()->where('active', true)->pluck('code')->all();
        if ($selected->status === ParcelTariffVersionStatus::Draft) {
            $rules = $rules->filter(fn (ParcelTariffRule $rule): bool => ($rule->kind !== ParcelTariffRuleKind::CustomsProvision || in_array($rule->scope, $activeCategoryCodes, true))
                && ($rule->kind !== ParcelTariffRuleKind::OutOfGauge || in_array($rule->item_code, $activeItemCodes, true)));
        }
        $historicalCategoryCodes = $selected->status === ParcelTariffVersionStatus::Published
            ? $rules->filter(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::CustomsProvision)->pluck('scope')->all()
            : [];
        $historicalItemCodes = $selected->status === ParcelTariffVersionStatus::Published
            ? $rules->filter(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::OutOfGauge)->pluck('item_code')->unique()->values()->all()
            : [];
        $categories = ParcelGoodsCategoryRecord::query()
            ->where(function (Builder $query) use ($historicalCategoryCodes): void {
                $query->where('active', true);
                if ($historicalCategoryCodes !== []) {
                    $query->orWhereIn('code', $historicalCategoryCodes);
                }
            })
            ->orderBy('label')
            ->get(['uuid', 'code', 'label', 'active']);
        $outOfGaugeItems = ParcelOutOfGaugeItem::query()
            ->where(function (Builder $query) use ($historicalItemCodes): void {
                $query->where('active', true);
                if ($historicalItemCodes !== []) {
                    $query->orWhereIn('code', $historicalItemCodes);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get();
        $grouped = collect(ParcelTariffRuleKind::values())
            ->mapWithKeys(fn (string $kind): array => [
                $kind => $rules->filter(fn (ParcelTariffRule $rule): bool => $rule->kind->value === $kind)
                    ->map(fn (ParcelTariffRule $rule): array => $this->serializeRule($rule))->values()->all(),
            ])->all();

        return [
            'selected_version' => $this->serializeVersion($selected),
            'versions' => $versions->map(fn (ParcelTariffVersion $version): array => $this->serializeVersion($version))->values()->all(),
            'rules' => $grouped,
            'ready' => $this->pending($selected) === [],
            'pending' => $this->pending($selected),
            'catalogue' => [
                'zones' => ['national', 'A', 'B', 'C'],
                'categories' => $categories->map(fn (ParcelGoodsCategoryRecord $category): array => [
                    'uuid' => $category->uuid,
                    'code' => $category->code,
                    'label' => $category->label,
                    'active' => $category->active,
                ])->values()->all(),
                'out_of_gauge_items' => $outOfGaugeItems->map(fn (ParcelOutOfGaugeItem $item): array => [
                    'uuid' => $item->uuid,
                    'code' => $item->code,
                    'label' => $item->label,
                    'family' => $item->family,
                    'handling_label' => $item->handling_label,
                    'requires_registration_number' => $item->requires_registration_number,
                    'requires_fuel_drained' => $item->requires_fuel_drained,
                    'active' => $item->active,
                ])->values()->all(),
            ],
        ];
    }

    public function createDraft(?string $sourceUuid, User $actor, bool $blank = false): ParcelTariffVersion
    {
        return DB::transaction(function () use ($sourceUuid, $actor, $blank): ParcelTariffVersion {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE parcel_tariff_versions IN EXCLUSIVE MODE');
            }

            $source = match (true) {
                $blank => null,
                $sourceUuid !== null => ParcelTariffVersion::query()->where('uuid', $sourceUuid)->firstOrFail(),
                default => ParcelTariffVersion::query()->where('status', ParcelTariffVersionStatus::Published)->orderByDesc('effective_at')->orderByDesc('version_number')->first(),
            };

            $nextVersion = ((int) ParcelTariffVersion::query()->max('version_number')) + 1;
            $draft = ParcelTariffVersion::query()->create([
                'version_number' => $nextVersion,
                'status' => ParcelTariffVersionStatus::Draft,
                'high_value_threshold_fcfa' => $source->high_value_threshold_fcfa ?? 300000,
                'return_amount_fcfa' => $source?->return_amount_fcfa,
                'created_by' => $actor->id,
                'copied_from_version_id' => $source?->id,
            ]);

            if ($source instanceof ParcelTariffVersion) {
                foreach ($source->rules()->where('active', true)->get() as $rule) {
                    $values = $rule->only([
                        'kind', 'scope', 'item_code', 'from_grams', 'to_grams', 'from_value_fcfa',
                        'to_value_fcfa', 'amount_fcfa', 'basis_points', 'minimum_basis_points',
                        'maximum_basis_points', 'multiplier', 'active', 'notes',
                    ]);
                    $draft->rules()->create($values);
                }
            }

            return $draft;
        });
    }

    public function deleteDraft(string $versionUuid): void
    {
        DB::transaction(function () use ($versionUuid): void {
            $version = ParcelTariffVersion::query()
                ->where('uuid', $versionUuid)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertDraft($version);

            if (ParcelTariffVersion::query()->where('id', '!=', $version->id)->doesntExist()) {
                throw ValidationException::withMessages([
                    'version_uuid' => 'Ce brouillon est la seule version disponible. Créez une autre version avant de le supprimer.',
                ]);
            }

            $version->rules()->delete();
            $version->delete();
        });
    }

    /** @param array<string, mixed> $data */
    public function saveDraft(array $data, User $actor): ParcelTariffVersion
    {
        return DB::transaction(function () use ($data, $actor): ParcelTariffVersion {
            $version = ParcelTariffVersion::query()->where('uuid', $data['version_uuid'])->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $version->high_value_threshold_fcfa = $data['high_value_threshold_fcfa'];
            if (array_key_exists('return_amount_fcfa', $data)) {
                $version->return_amount_fcfa = $data['return_amount_fcfa'];
            }
            $version->updated_by = $actor->id;
            $version->save();
            $version->rules()->delete();

            foreach ($data['rules'] as $rule) {
                $version->rules()->create([
                    'kind' => $rule['kind'],
                    'scope' => $rule['scope'] ?? null,
                    'item_code' => $rule['item_code'] ?? null,
                    'from_grams' => $rule['from_grams'] ?? null,
                    'to_grams' => $rule['to_grams'] ?? null,
                    'from_value_fcfa' => $rule['from_value_fcfa'] ?? null,
                    'to_value_fcfa' => $rule['to_value_fcfa'] ?? null,
                    'amount_fcfa' => $rule['amount_fcfa'] ?? null,
                    'basis_points' => $rule['basis_points'] ?? null,
                    'minimum_basis_points' => $rule['minimum_basis_points'] ?? null,
                    'maximum_basis_points' => $rule['maximum_basis_points'] ?? null,
                    'multiplier' => $rule['multiplier'] ?? null,
                    'active' => true,
                    'notes' => $rule['notes'] ?? null,
                ]);
            }

            return $version->refresh();
        });
    }

    /** @param array{version_uuid:string, code:string, label:string, provision_basis_points:int} $data */
    public function addCategory(array $data, User $actor): ParcelGoodsCategoryRecord
    {
        return DB::transaction(function () use ($data, $actor): ParcelGoodsCategoryRecord {
            $version = ParcelTariffVersion::query()->where('uuid', $data['version_uuid'])->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $category = ParcelGoodsCategoryRecord::query()->create([
                'code' => $data['code'],
                'label' => $data['label'],
                'active' => true,
                'created_by' => $actor->id,
            ]);
            $version->rules()->create([
                'kind' => ParcelTariffRuleKind::CustomsProvision,
                'scope' => $category->code,
                'basis_points' => $data['provision_basis_points'],
                'active' => true,
            ]);

            return $category;
        });
    }

    /** @param array{version_uuid:string, code:string, label:string, family:?string, handling_label:?string, requires_registration_number:bool, requires_fuel_drained:bool, prices:array<string, int|null>} $data */
    public function addOutOfGaugeItem(array $data, User $actor): ParcelOutOfGaugeItem
    {
        return DB::transaction(function () use ($data, $actor): ParcelOutOfGaugeItem {
            $version = ParcelTariffVersion::query()->where('uuid', $data['version_uuid'])->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $item = ParcelOutOfGaugeItem::query()->create([
                'code' => $data['code'],
                'label' => $data['label'],
                'family' => $data['family'] ?: 'divers',
                'handling_label' => $data['handling_label'],
                'requires_registration_number' => $data['requires_registration_number'],
                'requires_fuel_drained' => $data['requires_fuel_drained'],
                'sort_order' => ((int) ParcelOutOfGaugeItem::query()->max('sort_order')) + 10,
                'active' => true,
                'created_by' => $actor->id,
            ]);

            foreach ($data['prices'] as $zone => $amount) {
                if ($amount === null) {
                    continue;
                }

                $version->rules()->create([
                    'kind' => ParcelTariffRuleKind::OutOfGauge,
                    'item_code' => $item->code,
                    'scope' => $zone,
                    'amount_fcfa' => $amount,
                    'active' => true,
                ]);
            }

            return $item;
        });
    }

    public function archiveOutOfGaugeItem(string $code, string $versionUuid): void
    {
        DB::transaction(function () use ($code, $versionUuid): void {
            $version = ParcelTariffVersion::query()->where('uuid', $versionUuid)->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $item = ParcelOutOfGaugeItem::query()->where('code', $code)->lockForUpdate()->firstOrFail();
            $item->active = false;
            $item->archived_at = now();
            $item->save();
            $version->rules()->where('kind', ParcelTariffRuleKind::OutOfGauge->value)->where('item_code', $code)->delete();
        });
    }

    public function archiveCategory(string $code, string $versionUuid): void
    {
        DB::transaction(function () use ($code, $versionUuid): void {
            $version = ParcelTariffVersion::query()->where('uuid', $versionUuid)->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $category = ParcelGoodsCategoryRecord::query()->where('code', $code)->lockForUpdate()->firstOrFail();
            $category->active = false;
            $category->archived_at = now();
            $category->save();
            $version->rules()->where('kind', ParcelTariffRuleKind::CustomsProvision->value)->where('scope', $code)->delete();
        });
    }

    public function publish(string $versionUuid, ?CarbonInterface $effectiveAt, User $actor): ParcelTariffVersion
    {
        return DB::transaction(function () use ($versionUuid, $effectiveAt, $actor): ParcelTariffVersion {
            $version = ParcelTariffVersion::query()->where('uuid', $versionUuid)->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);
            $pending = $this->pending($version);
            if ($pending !== []) {
                throw ValidationException::withMessages(['version_uuid' => 'Publication impossible : '.$pending[0]]);
            }

            $version->status = ParcelTariffVersionStatus::Published;
            $version->effective_at = CarbonImmutable::instance($effectiveAt ?? now());
            $version->published_at = now();
            $version->published_by = $actor->id;
            $version->save();

            return $version;
        });
    }

    /** @return list<string> */
    public function pending(ParcelTariffVersion $version): array
    {
        $rules = $version->rules()->where('active', true)->get();
        $pending = [];
        $weights = $rules->filter(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::WeightTier)->sortBy('from_grams')->values();
        if ($weights->isEmpty()) {
            $pending[] = 'Poids : ajoutez des tranches pour définir le tarif de base selon le poids du colis.';
        } else {
            if ((int) $weights->first()->from_grams !== 1
                || $weights->last()->to_grams === null
                || ! $weights->every(fn (ParcelTariffRule $rule): bool => $rule->from_grams !== null && $rule->to_grams !== null)
                || ! $this->rangesAreContinuous($weights, 'from_grams', 'to_grams')) {
                $pending[] = 'Poids : faites commencer la grille à 0 kg, reliez toutes les tranches sans trou ni chevauchement et indiquez la limite de poids maximale acceptée.';
            }

            foreach ($weights as $index => $rule) {
                if ($rule->amount_fcfa === null) {
                    $pending[] = 'Poids : renseignez le tarif de base en FCFA pour la tranche '.$this->weightRangeLabel($rule, $index).'.';
                }
            }
        }

        $zoneDescriptions = [
            'A' => 'Bénin ↔ Togo et Togo ↔ Ghana',
            'B' => 'Bénin ↔ Ghana',
            'C' => 'Bénin, Togo ou Ghana ↔ Côte d’Ivoire',
        ];
        foreach ($zoneDescriptions as $zone => $corridors) {
            if (! $rules->contains(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::ZoneMultiplier && $rule->scope === $zone && $rule->multiplier !== null)) {
                $pending[] = "Zones : saisissez le multiplicateur de la zone {$zone} ({$corridors}). Il servira à multiplier le tarif de base calculé selon le poids.";
            }
        }

        $values = $rules->filter(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::ValueSurcharge)->sortBy('from_value_fcfa')->values();
        if ($values->isEmpty()) {
            $pending[] = 'Valeur : ajoutez des tranches pour définir le taux appliqué selon la valeur déclarée.';
        } else {
            if ($values->first()->from_value_fcfa === null
                || (int) $values->first()->from_value_fcfa !== 0
                || $values->last()->to_value_fcfa !== null
                || ! $this->rangesAreContinuous($values, 'from_value_fcfa', 'to_value_fcfa')) {
                $pending[] = 'Valeur : faites commencer la première tranche à 0 FCFA, couvrez toutes les valeurs sans trou ni chevauchement et laissez la dernière sans limite supérieure.';
            }

            foreach ($values as $index => $rule) {
                $missing = [];
                if ($rule->basis_points === null) {
                    $missing[] = 'taux proposé';
                }
                if ($rule->minimum_basis_points === null) {
                    $missing[] = 'plancher d’ajustement agent';
                }
                if ($rule->maximum_basis_points === null) {
                    $missing[] = 'plafond réseau';
                }

                if ($missing !== []) {
                    $pending[] = 'Valeur '.$this->valueRangeLabel($rule, $index).' : renseignez le '.implode(', le ', $missing).'.';
                }
            }
        }

        $activeCategories = ParcelGoodsCategoryRecord::query()->where('active', true)->pluck('code')->all();
        if ($activeCategories === []) {
            $pending[] = 'Douane : créez au moins une catégorie dans le formulaire en bas de l’onglet Douane pour définir les provisions selon le type de colis.';
        }
        foreach ($activeCategories as $code) {
            if (! $rules->contains(fn (ParcelTariffRule $rule): bool => $rule->kind === ParcelTariffRuleKind::CustomsProvision && $rule->scope === $code && $rule->basis_points !== null)) {
                $label = ParcelGoodsCategoryRecord::query()->where('code', $code)->value('label');
                $pending[] = "Douane : indiquez le pourcentage de la valeur déclarée à provisionner pour la catégorie « {$label} ».";
            }
        }

        return $pending;
    }

    public function assertDraft(ParcelTariffVersion $version): void
    {
        abort_unless($version->status === ParcelTariffVersionStatus::Draft, 409, 'Cette version est publiée et ne peut plus être modifiée.');
    }

    private function ensureDraft(): void
    {
        DB::transaction(function (): void {
            if (ParcelTariffVersion::query()->exists()) {
                return;
            }
            ParcelTariffVersion::query()->create([
                'version_number' => 1,
                'status' => ParcelTariffVersionStatus::Draft,
                'high_value_threshold_fcfa' => 300000,
            ]);
        });
    }

    /** @param Collection<int, ParcelTariffRule> $ranges */
    private function rangesAreContinuous(Collection $ranges, string $from, string $to): bool
    {
        foreach ($ranges->values() as $index => $rule) {
            $next = $ranges->values()->get($index + 1);
            if ($next !== null && ($rule->{$to} === null || (int) $next->{$from} !== (int) $rule->{$to} + 1)) {
                return false;
            }
        }

        return true;
    }

    private function weightRangeLabel(ParcelTariffRule $rule, int $index): string
    {
        if ($rule->from_grams === null) {
            return 'tranche '.($index + 1);
        }

        $fromGrams = (int) $rule->from_grams === 1 ? 0 : (int) $rule->from_grams - 1;
        $from = $this->formatKilograms($fromGrams);
        if ($rule->to_grams === null) {
            return 'à partir de '.$from.' kg';
        }

        $to = $this->formatKilograms((int) $rule->to_grams);

        return $from.' à '.$to.' kg';
    }

    private function formatKilograms(int $grams): string
    {
        return rtrim(rtrim(number_format($grams / 1000, 3, ',', ' '), '0'), ',');
    }

    private function valueRangeLabel(ParcelTariffRule $rule, int $index): string
    {
        if ($rule->from_value_fcfa === null) {
            return 'tranche '.($index + 1);
        }

        $from = number_format((int) $rule->from_value_fcfa, 0, ',', ' ');
        if ($rule->to_value_fcfa === null) {
            return 'à partir de '.$from.' FCFA';
        }

        $to = number_format((int) $rule->to_value_fcfa, 0, ',', ' ');

        return $from.' à '.$to.' FCFA';
    }

    /** @return array<string, mixed> */
    private function serializeVersion(ParcelTariffVersion $version): array
    {
        return [
            'uuid' => $version->uuid,
            'version_number' => $version->version_number,
            'status' => $version->status->value,
            'high_value_threshold_fcfa' => $version->high_value_threshold_fcfa,
            'return_amount_fcfa' => $version->return_amount_fcfa,
            'effective_at' => $version->effective_at?->toIso8601String(),
            'published_at' => $version->published_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeRule(ParcelTariffRule $rule): array
    {
        return [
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
            'notes' => $rule->notes,
        ];
    }
}
