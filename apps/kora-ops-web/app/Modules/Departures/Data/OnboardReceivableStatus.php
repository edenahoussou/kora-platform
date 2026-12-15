<?php

namespace App\Modules\Departures\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

/**
 * Cycle de reversement d'une créance espèces. Dérivé des allocations
 * validées : jamais de solde stocké sans journal.
 */
enum OnboardReceivableStatus: string
{
    use HasEnumUtilities;

    case Pending = 'pending';
    case PartiallyRemitted = 'partially_remitted';
    case Settled = 'settled';
}
