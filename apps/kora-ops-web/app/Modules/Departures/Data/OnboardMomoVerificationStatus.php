<?php

namespace App\Modules\Departures\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

/**
 * Rapprochement d'une déclaration Mobile Money faite à bord : la saisie du
 * convoyeur (numéro + référence) reste « en attente » tant que la direction
 * n'a pas vérifié l'arrivée effective des fonds sur le compte de l'agence.
 * Indépendant du statut du paiement et du billet.
 */
enum OnboardMomoVerificationStatus: string
{
    use HasEnumUtilities;

    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
}
