<?php

namespace App\Modules\IdentityAccess\Services;

use App\Modules\IdentityAccess\Data\OAuthProvider;
use App\Modules\Settings\Settings\IntegrationsSettings;

/**
 * Résout les identifiants OAuth d'un fournisseur et les injecte dans la
 * configuration Socialite au moment de l'appel.
 *
 * Deux sources coexistent volontairement :
 * - les réglages OPS (chiffrés en base), qui ont la priorité et permettent
 *   de changer un secret sans redéployer ni redémarrer les workers ;
 * - les variables d'environnement, utilisées en repli pour les
 *   environnements où l'admin n'a pas encore saisi les valeurs.
 *
 * Aucun secret n'est journalisé ni retourné par cette classe : seule la
 * présence des identifiants est exposée via {@see self::isConfigured()}.
 */
class OAuthProviderConfigurator
{
    /** @var array<string, array{label: string, client_id: string, client_secret: string, redirect: string}> */
    private const FIELDS = [
        'google' => [
            'label' => 'Google',
            'client_id' => 'googleOauthClientId',
            'client_secret' => 'googleOauthClientSecret',
            'redirect' => 'googleOauthRedirect',
        ],
        'facebook' => [
            'label' => 'Facebook',
            'client_id' => 'facebookOauthClientId',
            'client_secret' => 'facebookOauthClientSecret',
            'redirect' => 'facebookOauthRedirect',
        ],
        'tiktok' => [
            'label' => 'TikTok',
            'client_id' => 'tiktokOauthClientId',
            'client_secret' => 'tiktokOauthClientSecret',
            'redirect' => 'tiktokOauthRedirect',
        ],
    ];

    public function __construct(private readonly IntegrationsSettings $settings) {}

    /**
     * Indique si le fournisseur possède à la fois un Client ID et un secret,
     * quelle qu'en soit la source.
     */
    public function isConfigured(OAuthProvider $provider): bool
    {
        $credentials = $this->credentials($provider);

        return filled($credentials['client_id']) && filled($credentials['client_secret']);
    }

    /**
     * Applique les identifiants effectifs à `config('services.<provider>')`
     * pour que Socialite construise son driver avec les bonnes valeurs.
     */
    public function applyToSocialite(OAuthProvider $provider): void
    {
        $credentials = $this->credentials($provider);

        config([
            'services.'.$provider->value => [
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'redirect' => $credentials['redirect'],
            ],
        ]);
    }

    /**
     * Décrit l'état de configuration, sans jamais exposer de secret.
     *
     * @return array<string, array{label: string, configured: bool, redirect: string, redirect_uri: string}>
     */
    public function status(): array
    {
        $status = [];

        foreach (OAuthProvider::cases() as $provider) {
            $credentials = $this->credentials($provider);

            $status[$provider->value] = [
                'label' => self::FIELDS[$provider->value]['label'],
                'configured' => $this->isConfigured($provider),
                'redirect' => $credentials['redirect'],
                'redirect_uri' => $this->absoluteRedirectUri($credentials['redirect']),
            ];
        }

        return $status;
    }

    /**
     * Convertit un chemin relatif (`/api/v1/...`) en URI absolue sur le
     * domaine de l'application, forme attendue par Meta et TikTok.
     */
    public function absoluteRedirectUri(?string $redirect = null): string
    {
        $redirect = $redirect ?: '/api/v1/auth/oauth/tiktok/callback';

        if (str_starts_with($redirect, 'http://') || str_starts_with($redirect, 'https://')) {
            return $redirect;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($redirect, '/');
    }

    /**
     * @return array{client_id: string|null, client_secret: string|null, redirect: string}
     */
    private function credentials(OAuthProvider $provider): array
    {
        $fields = self::FIELDS[$provider->value];
        $environment = (array) config('services.'.$provider->value, []);

        return [
            'client_id' => $this->resolve($this->settings->{$fields['client_id']}, $environment['client_id'] ?? null),
            'client_secret' => $this->resolve($this->settings->{$fields['client_secret']}, $environment['client_secret'] ?? null),
            'redirect' => (string) ($this->settings->{$fields['redirect']} ?: ($environment['redirect'] ?? '')),
        ];
    }

    private function resolve(?string $fromSettings, mixed $fromEnvironment): ?string
    {
        if (filled($fromSettings)) {
            return (string) $fromSettings;
        }

        return filled($fromEnvironment) ? (string) $fromEnvironment : null;
    }
}
