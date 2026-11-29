<?php

namespace App\Modules\IdentityAccess\Exceptions;

use App\Modules\IdentityAccess\Data\OAuthProvider;
use RuntimeException;

/**
 * Levée lorsqu'un fournisseur OAuth est activé côté mobile mais que
 * l'environnement serveur n'a pas encore reçu ses identifiants.
 *
 * Le mobile reçoit alors un message actionnable plutôt qu'un échec
 * générique de validation de jeton, ce qui évite de chercher un bug
 * côté SDK alors que la configuration OPS est simplement incomplète.
 */
class OAuthProviderNotConfiguredException extends RuntimeException
{
    public function __construct(public readonly OAuthProvider $provider)
    {
        parent::__construct(sprintf(
            'La connexion avec %s n\'est pas configurée sur cet environnement. '
            .'Renseignez le Client ID et le Client secret dans KORA OPS → Paramétrage → Intégrations.',
            self::label($provider),
        ));
    }

    public static function label(OAuthProvider $provider): string
    {
        return match ($provider) {
            OAuthProvider::Google => 'Google',
            OAuthProvider::Facebook => 'Facebook',
            OAuthProvider::TikTok => 'TikTok',
        };
    }

    public function errorCode(): string
    {
        return 'provider_not_configured';
    }
}
