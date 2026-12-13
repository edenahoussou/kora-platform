<?php

namespace App\Modules\Departures\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Models\User;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Support\Models\KoraModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Remise d'espèces de la vente terrain à un responsable (partielle ou
 * globale). Au MVP, la réception par le responsable vaut validation.
 *
 * `holder_type` distingue la remise d'un convoyeur (créance personnelle)
 * de celle d'une agence (caisse d'agence, tous vendeurs confondus) ;
 * `conductor_user_id` reste la personne qui a remis ou déclaré la remise.
 *
 * @property OnboardHolderType $holder_type
 * @property OnboardRemittanceStatus $status
 */
class OnboardRemittance extends KoraModel
{
    use HasPublicUuid;

    protected $fillable = [
        'uuid',
        'holder_type',
        'conductor_user_id',
        'agency_id',
        'received_by',
        'amount',
        'currency',
        'reference',
        'status',
    ];

    /** @return BelongsTo<User, $this> */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_user_id');
    }

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<OnboardRemittanceAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(OnboardRemittanceAllocation::class, 'remittance_id');
    }

    protected function casts(): array
    {
        return [
            'holder_type' => OnboardHolderType::class,
            'status' => OnboardRemittanceStatus::class,
        ];
    }
}
