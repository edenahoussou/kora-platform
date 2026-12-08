<?php

namespace App\Modules\Parcels\Models;

use App\Modules\Payments\Models\Payment;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable|null $superseded_at
 * @property array<string, mixed>|null $pricing_snapshot
 */
class ParcelCharge extends KoraModel
{
    protected $fillable = ['parcel_id', 'tariff_version_id', 'pricing_snapshot', 'tax_rule_id', 'return_leg', 'total', 'net', 'tax', 'tax_code', 'tax_rate', 'fiscal_group', 'settled_payment_id', 'superseded_at'];

    protected function casts(): array
    {
        return [
            'pricing_snapshot' => 'array',
            'return_leg' => 'boolean',
            'tax_rate' => 'decimal:4',
            'superseded_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ParcelTariffVersion, $this> */
    public function tariffVersion(): BelongsTo
    {
        return $this->belongsTo(ParcelTariffVersion::class);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /**
     * Toutes les tentatives de paiement de ce devis, dans l’ordre de création.
     * Chargée par le détail client pour exposer la tentative en cours.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function settledPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
