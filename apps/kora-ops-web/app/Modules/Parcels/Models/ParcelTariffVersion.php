<?php

namespace App\Modules\Parcels\Models;

use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property ParcelTariffVersionStatus $status
 * @property CarbonImmutable|null $effective_at
 * @property CarbonImmutable|null $published_at
 * @property int|null $updated_by
 * @property int|null $published_by
 */
class ParcelTariffVersion extends KoraModel
{
    protected $fillable = [
        'version_number', 'status', 'high_value_threshold_fcfa', 'return_amount_fcfa', 'effective_at',
        'published_at', 'created_by', 'updated_by', 'published_by', 'copied_from_version_id',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'status' => ParcelTariffVersionStatus::class,
            'return_amount_fcfa' => 'integer',
            'high_value_threshold_fcfa' => 'integer',
            'effective_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    public static function effective(): ?self
    {
        return self::query()->where('status', ParcelTariffVersionStatus::Published)
            ->where(fn ($query) => $query->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->orderByRaw('COALESCE(effective_at, published_at) DESC')->orderByDesc('version_number')->first();
    }

    /** @return HasMany<ParcelTariffRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(ParcelTariffRule::class, 'tariff_version_id');
    }

    /** @return BelongsTo<self, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_version_id');
    }
}
