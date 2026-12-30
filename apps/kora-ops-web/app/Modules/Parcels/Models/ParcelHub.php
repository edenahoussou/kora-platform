<?php

namespace App\Modules\Parcels\Models;

use App\Modules\BusNetwork\Models\Stop;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $replaced_at
 * @property int|null $replaced_by_id
 */
class ParcelHub extends KoraModel
{
    public const KIND_AGENCY = 'agency';

    public const KIND_PARTNER_POINT = 'partner_point';

    protected $fillable = [
        'agency_id', 'kora_point_id', 'kind', 'counter_label', 'address', 'phone',
        'hours_weekday', 'hours_weekend', 'stop_id', 'enabled', 'supports_weighing', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'supports_weighing' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'replaced_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    /** @return BelongsTo<KoraPoint, $this> */
    public function koraPoint(): BelongsTo
    {
        return $this->belongsTo(KoraPoint::class);
    }

    /** @return BelongsTo<Stop, $this> */
    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class);
    }

    /**
     * Locations offered to new parcels: open and not replaced by a newer version.
     *
     * @param  Builder<ParcelHub>  $query
     * @return Builder<ParcelHub>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('enabled', true)->whereNull('archived_at')->whereNull('replaced_at');
    }

    /**
     * @param  Builder<ParcelHub>  $query
     * @return Builder<ParcelHub>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('replaced_at');
    }

    /**
     * Locations no parcel ever referenced, whatever the parcel status.
     *
     * @param  Builder<ParcelHub>  $query
     * @return Builder<ParcelHub>
     */
    public function scopeNeverUsed(Builder $query): Builder
    {
        foreach (['deposit_hub_id', 'destination_hub_id', 'custody_hub_id', 'inspection_hub_id'] as $column) {
            $query->whereNotExists(fn (QueryBuilder $parcels) => $parcels->from('parcels')
                ->whereColumn('parcels.'.$column, 'parcel_hubs.id'));
        }

        return $query->whereNotExists(fn (QueryBuilder $events) => $events->from('parcel_events')
            ->whereColumn('parcel_events.hub_id', 'parcel_hubs.id'));
    }

    /**
     * Never used, and no previous version: a version only exists once a parcel used the location.
     *
     * @param  Builder<ParcelHub>  $query
     * @return Builder<ParcelHub>
     */
    public function scopeDeletable(Builder $query): Builder
    {
        return $query->current()->neverUsed()
            ->whereNotExists(fn (QueryBuilder $versions) => $versions->from('parcel_hubs', 'previous_versions')
                ->whereColumn('previous_versions.replaced_by_id', 'parcel_hubs.id'));
    }

    public function isUsed(): bool
    {
        return ! self::query()->neverUsed()->whereKey($this->id)->exists();
    }

    /** A replaced location stays open for the parcels that already reference it. */
    public function isReplaced(): bool
    {
        return $this->replaced_at !== null;
    }

    /** @return list<int> This location and the previous versions it replaced. */
    public function versionIds(): array
    {
        return array_values([$this->id, ...self::query()->where('replaced_by_id', $this->id)->pluck('id')->all()]);
    }

    /** Opening, closing and scale state follow the current version; contact details stay historical. */
    public function syncPreviousVersions(): void
    {
        self::query()->where('replaced_by_id', $this->id)->update([
            'enabled' => $this->enabled,
            'supports_weighing' => $this->supports_weighing,
            'archived_at' => $this->archived_at,
        ]);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isActive(): bool
    {
        return $this->enabled && ! $this->isArchived();
    }

    /**
     * Label shown to the sender. The operator-set counter label wins so two
     * hubs in the same city can be told apart; the stop name is the fallback.
     */
    public function displayName(): ?string
    {
        $label = trim((string) $this->counter_label);

        return $label !== '' ? $label : $this->stop?->name;
    }

    public function contactAddress(): ?string
    {
        $address = trim((string) $this->address);

        return $address !== '' ? $address : $this->koraPoint?->address;
    }

    public function contactPhone(): ?string
    {
        $phone = trim((string) $this->phone);

        return $phone !== '' ? $phone : $this->koraPoint?->phone;
    }

    /**
     * Public counter card: what the sender needs to find and call the counter.
     *
     * @return array{
     *     uuid:string|null, city:string|null, name:string|null, counter_label:string|null,
     *     address:string|null, phone:string|null, hours:array{weekday:string|null, weekend:string|null}
     * }
     */
    public function publicProfile(): array
    {
        return [
            'uuid' => $this->uuid,
            'city' => $this->stop?->city,
            'name' => $this->displayName(),
            'counter_label' => $this->counter_label,
            'address' => $this->contactAddress(),
            'phone' => $this->contactPhone(),
            'hours' => [
                'weekday' => $this->hours_weekday,
                'weekend' => $this->hours_weekend,
            ],
        ];
    }
}
