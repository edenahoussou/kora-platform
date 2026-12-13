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
use Illuminate\Support\Carbon;

/**
 * Remise d'espèces de la vente convoyeur à un responsable (partielle ou
 * globale). Déclarée par l'agence puis confirmée par les deux parties : une
 * remise ne solde des créances qu'une fois `confirmed`.
 *
 * `holder_type` distingue la remise d'un convoyeur (créance personnelle)
 * de celle d'une agence (caisse d'agence, tous vendeurs confondus) ;
 * `conductor_user_id` reste la personne qui a remis ou déclaré la remise.
 *
 * @property OnboardHolderType $holder_type
 * @property OnboardRemittanceStatus $status
 * @property int $amount
 * @property string $currency
 * @property string|null $reference
 * @property int $conductor_user_id
 * @property int|null $agency_id
 * @property int|null $received_by
 * @property int|null $declared_by
 * @property Carbon|null $declared_at
 * @property Carbon|null $conductor_confirmed_at
 * @property Carbon|null $receiver_confirmed_at
 * @property int|null $conductor_confirmed_by
 * @property int|null $receiver_confirmed_by
 * @property string|null $rejection_reason
 * @property Carbon|null $created_at
 * @property User|null $declarer
 * @property User|null $conductorConfirmer
 * @property User|null $receiverConfirmer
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
        'declared_at',
        'declared_by',
        'conductor_confirmed_at',
        'conductor_confirmed_by',
        'receiver_confirmed_at',
        'receiver_confirmed_by',
        'rejection_reason',
    ];

    /** @return BelongsTo<User, $this> */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function declarer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function conductorConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_confirmed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiverConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_confirmed_by');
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
            'amount' => 'integer',
            'declared_at' => 'datetime',
            'conductor_confirmed_at' => 'datetime',
            'receiver_confirmed_at' => 'datetime',
        ];
    }

    /** Le convoyeur n'a pas encore apposé sa confirmation. */
    public function isAwaitingConductor(): bool
    {
        return $this->holder_type === OnboardHolderType::User
            && $this->conductor_confirmed_at === null;
    }

    /** L'agence n'a pas encore apposé sa confirmation. */
    public function isAwaitingReceiver(): bool
    {
        return $this->receiver_confirmed_at === null;
    }

    /**
     * Une remise de convoyeur n'est complète que si les deux parties ont
     * confirmé ; une remise d'agence, par sa caisse interne, dès réception.
     */
    public function isFullyConfirmed(): bool
    {
        return ! $this->isAwaitingReceiver()
            && ! $this->isAwaitingConductor()
            && $this->status === OnboardRemittanceStatus::Confirmed;
    }
}
