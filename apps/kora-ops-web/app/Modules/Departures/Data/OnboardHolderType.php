<?php

namespace App\Modules\Departures\Data;

use App\Models\User;
use App\Modules\IdentityAccess\Data\SystemRole;

/**
 * Porteur d'une créance née d'une vente convoyeur (MEZ-197).
 *
 * Un convoyeur encaisse pour lui-même : l'espèces est dans sa poche jusqu'au
 * reversement, la créance lui est opposée. Un agent ou un chef d'agence
 * encaisse pour son agence : l'espèces est dans la caisse de l'agence, et
 * c'est l'agence — pas la personne qui tenait le terminal — qui doit le
 * reversement. Le vendeur reste tracé séparément sur la créance.
 */
enum OnboardHolderType: string
{
    case User = 'user';

    case Agency = 'agency';

    /**
     * Rôles qui engagent la caisse de leur agence plutôt que leur propre
     * poche. Volontairement restreint aux rôles d'agence : un convoyeur qui
     * aurait aussi un rôle d'agence reste porté par l'agence, ce qui est le
     * cas le plus protecteur pour lui.
     *
     * @var list<SystemRole>
     */
    private const array AGENCY_HOLDERS = [
        SystemRole::AgencyAgent,
        SystemRole::AgencyManager,
    ];

    public static function for(User $seller): self
    {
        return $seller->hasAnyRole(array_map(fn (SystemRole $role): string => $role->value, self::AGENCY_HOLDERS))
            ? self::Agency
            : self::User;
    }

    public function isAgency(): bool
    {
        return $this === self::Agency;
    }
}
