<?php

namespace App\Modules\Departures\Models;

use App\Modules\Support\Models\KoraModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Affectation d'une remise aux créances du convoyeur (FIFO). C'est cette
 * table qui rend possibles les reversements partiels successifs et les
 * remises globales couvrant plusieurs ventes.
 */
class OnboardRemittanceAllocation extends KoraModel
{
    protected $fillable = [
        'remittance_id',
        'receivable_id',
        'amount',
    ];

    /** @return BelongsTo<OnboardRemittance, $this> */
    public function remittance(): BelongsTo
    {
        return $this->belongsTo(OnboardRemittance::class, 'remittance_id');
    }

    /** @return BelongsTo<OnboardReceivable, $this> */
    public function receivable(): BelongsTo
    {
        return $this->belongsTo(OnboardReceivable::class, 'receivable_id');
    }
}
