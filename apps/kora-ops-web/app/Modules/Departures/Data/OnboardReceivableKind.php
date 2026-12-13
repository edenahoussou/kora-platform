<?php

namespace App\Modules\Departures\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

/**
 * Nature de la créance née d'une vente convoyeur : dette espèces à reverser
 * (cash_due) ou déclaration Mobile Money à rapprocher (momo_declared).
 * Une déclaration MoMo n'est PAS automatiquement une dette du convoyeur.
 */
enum OnboardReceivableKind: string
{
    use HasEnumUtilities;

    case CashDue = 'cash_due';
    case MomoDeclared = 'momo_declared';
}
