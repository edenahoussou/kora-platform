<?php

namespace App\Modules\Departures\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Models\User;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Support\Models\KoraModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Remise d'espèces du convoyeur à un responsable (partielle ou globale).
 * Au MVP, la réception par le responsable vaut validation.
 *
 * @property OnboardRemittanceStatus $status
 */
class OnboardRemittance extends KoraModel
{
    use HasPublicUuid;

    protected $fillable = [
        'uuid',
        'conductor_user_id',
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
            'status' => OnboardRemittanceStatus::class,
        ];
    }
}
