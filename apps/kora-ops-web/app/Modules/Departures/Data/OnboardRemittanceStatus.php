<?php

namespace App\Modules\Departures\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

/**
 * Cycle d'une remise d'espèces de la vente convoyeur (MEZ-197).
 *
 * La remise naît `declared` : l'agence enregistre avoir reçu l'espèce. Elle
 * ne devient `confirmed` — et ne solde donc les créances — que lorsque le
 * convoyeur ET l'agence ont confirmé le même montant. `rejected` fige un
 * désaccord : la remise ne compte pas et les créances restent ouvertes.
 *
 * Une remise portée par une agence (`holder_type: agency`) ne concerne pas
 * un convoyeur : la caisse étant interne à l'agence, la confirmation de
 * réception suffit.
 */
enum OnboardRemittanceStatus: string
{
    use HasEnumUtilities;

    case Declared = 'declared';

    case Confirmed = 'confirmed';

    case Rejected = 'rejected';

    public function isSettled(): bool
    {
        return $this === self::Confirmed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Declared => 'Déclarée, en attente de confirmation',
            self::Confirmed => 'Confirmée par les deux parties',
            self::Rejected => 'Rejetée',
        };
    }
}
