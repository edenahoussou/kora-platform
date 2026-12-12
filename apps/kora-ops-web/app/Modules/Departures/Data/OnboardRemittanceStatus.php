<?php

namespace App\Modules\Departures\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

/**
 * Cycle d'une remise d'espèces du convoyeur. Au MVP, la réception par un
 * responsable autorisé EST la validation (validated immédiat) ; rejected
 * reste disponible pour une double validation ultérieure.
 */
enum OnboardRemittanceStatus: string
{
    use HasEnumUtilities;

    case Validated = 'validated';
    case Rejected = 'rejected';
}
