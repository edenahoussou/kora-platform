<?php

namespace App\Modules\Parcels\Models;

use App\Modules\BusNetwork\Models\Stop;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable|null $archived_at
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
     * @param  Builder<ParcelHub>  $query
     * @return Builder<ParcelHub>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('enabled', true)->whereNull('archived_at');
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
