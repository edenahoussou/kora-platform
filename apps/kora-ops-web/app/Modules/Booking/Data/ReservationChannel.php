<?php

namespace App\Modules\Booking\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

enum ReservationChannel: string
{
    use HasEnumUtilities;

    case Online = 'online';
    case Counter = 'counter';
    case Mobile = 'mobile';
    case Ops = 'ops';
    case CompanyPortal = 'company_portal';

    /**
     * Vente convoyeur par le convoyeur (MEZ-196/MEZ-197) : réservation créée
     * depuis le terminal de l'équipage sur un départ en cours. Distinct de
     * `counter` pour que la recette embarquée soit attribuable au canal.
     */
    case Onboard = 'onboard';
}
