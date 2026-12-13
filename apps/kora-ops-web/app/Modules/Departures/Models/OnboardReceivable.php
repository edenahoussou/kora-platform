<?php

namespace App\Modules\Departures\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Models\User;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Models\Payment;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Créance née d'une vente convoyeur : espèces à reverser (cash_due) ou
 * déclaration Mobile Money à rapprocher (momo_declared).
 *
 * `holder_type` dit à qui la créance est opposée : le vendeur lui-même
 * (`user`, cas du convoyeur) ou son agence (`agency`, cas d'un agent ou
 * d'un chef d'agence, dont l'espèces entre en caisse d'agence).
 * `conductor_user_id` reste la personne qui a encaissé, quel que soit le
 * porteur. Le solde reversé est TOUJOURS dérivé des allocations validées.
 *
 * @property OnboardHolderType $holder_type
 * @property OnboardReceivableKind $kind
 * @property OnboardReceivableStatus $status
 * @property OnboardMomoVerificationStatus|null $verification_status
 * @property CarbonImmutable|null $verified_at
 */
class OnboardReceivable extends KoraModel
{
    use HasPublicUuid;

    protected $fillable = [
        'uuid',
        'payment_id',
        'holder_type',
        'conductor_user_id',
        'agency_id',
        'departure_id',
        'kind',
        'amount',
        'currency',
        'verification_status',
        'verified_by',
        'verified_at',
        'verification_note',
        'status',
    ];

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** Personne qui a encaissé la vente (pas nécessairement le porteur). */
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

    public function isAgencyHeld(): bool
    {
        return $this->holder_type === OnboardHolderType::Agency;
    }

    /** @return BelongsTo<Departure, $this> */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(Departure::class);
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return HasMany<OnboardRemittanceAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(OnboardRemittanceAllocation::class, 'receivable_id');
    }

    /**
     * Montant déjà reversé et confirmé par les deux parties sur cette
     * créance (espèces). Dérivé du journal — jamais stocké.
     */
    public function remittedAmount(): int
    {
        return (int) $this->allocations()
            ->whereHas('remittance', fn ($query) => $query->where('status', OnboardRemittanceStatus::Confirmed->value))
            ->sum('amount');
    }

    /**
     * Montant déjà affecté à une remise déclarée mais pas encore confirmée.
     * Il n'éteint pas la dette, mais il empêche de le déclarer deux fois.
     */
    public function declaredPendingAmount(): int
    {
        return (int) $this->allocations()
            ->whereHas('remittance', fn ($query) => $query->where('status', OnboardRemittanceStatus::Declared->value))
            ->sum('amount');
    }

    /** Dette espèces encore ouverte (les remises déclarées comptent encore). */
    public function outstandingAmount(): int
    {
        return max(0, (int) $this->amount - $this->remittedAmount());
    }

    /** Ce qu'il reste possible de déclarer sans doublon. */
    public function availableAmount(): int
    {
        return max(0, $this->outstandingAmount() - $this->declaredPendingAmount());
    }

    protected function casts(): array
    {
        return [
            'holder_type' => OnboardHolderType::class,
            'kind' => OnboardReceivableKind::class,
            'status' => OnboardReceivableStatus::class,
            'verification_status' => OnboardMomoVerificationStatus::class,
            'verified_at' => 'immutable_datetime',
        ];
    }
}
