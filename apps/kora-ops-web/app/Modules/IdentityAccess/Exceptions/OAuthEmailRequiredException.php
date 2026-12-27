<?php

namespace App\Modules\IdentityAccess\Exceptions;

use RuntimeException;

class OAuthEmailRequiredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Votre compte social ne nous a pas transmis d\'adresse email. '
            .'Vérifiez votre numéro de téléphone ou votre email pour continuer.',
        );
    }
}
