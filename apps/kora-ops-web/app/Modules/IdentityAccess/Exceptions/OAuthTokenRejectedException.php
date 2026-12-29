<?php

namespace App\Modules\IdentityAccess\Exceptions;

use RuntimeException;
use Throwable;

/** Le fournisseur refuse le jeton, ou le jeton n'a pas été émis pour KORA. */
class OAuthTokenRejectedException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct("Le jeton OAuth fourni n'est pas valide ou a expiré.", 0, $previous);
    }
}
