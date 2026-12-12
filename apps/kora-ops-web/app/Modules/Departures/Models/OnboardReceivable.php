<?php

namespace App\Modules\Departures\Models;

use App\Models\Concerns\HasPublicUuid;
use App\Models\User;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Créance née d'une vente à bord : espèces à reverser par le convoyeur
 * (cash_due) ou déclaration Mobile Money à rapprocher (momo_declared).
 * Le solde reversé est TOUJOURS dérivé des allocations validées.
 *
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

    /** @return BelongsTo<User, $this> */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_user_id');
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
     * Montant déjà reversé et validé sur cette créance (espèces).
     * Dérivé du journal — jamais stocké.
     */
    public function remittedAmount(): int
    {
        return (int) $this->allocations()
            ->whereHas('remittance', fn ($query) => $query->where('status', OnboardRemittanceStatus::Validated->value))
            ->sum('amount');
    }

    public function outstandingAmount(): int
    {
        return max(0, (int) $this->amount - $this->remittedAmount());
    }

    protected function casts(): array
    {
        return [
            'kind' => OnboardReceivableKind::class,
            'status' => OnboardReceivableStatus::class,
            'verification_status' => OnboardMomoVerificationStatus::class,
            'verified_at' => 'immutable_datetime',
        ];
    }
}
