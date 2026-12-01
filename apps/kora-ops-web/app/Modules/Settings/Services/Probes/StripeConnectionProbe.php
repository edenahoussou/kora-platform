<?php

namespace App\Modules\Settings\Services\Probes;

use App\Modules\Settings\Contracts\IntegrationConnectionProbe;
use App\Modules\Settings\Data\ConnectionProbeResult;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Stripe\Balance;
use Stripe\Stripe;
use Throwable;

/**
 * Vérifie qu'une clé secrète Stripe est acceptée par l'API.
 *
 * L'appel est volontairement en lecture seule (solde du compte) : il ne crée
 * ni ne modifie aucun objet Stripe.
 */
final class StripeConnectionProbe implements IntegrationConnectionProbe
{
    public function __construct(private readonly IntegrationsSettings $settings) {}

    public function provider(): string
    {
        return 'stripe';
    }

    public function test(): ConnectionProbeResult
    {
        $startedAt = microtime(true);
        $environment = $this->settings->stripeEnvironment ?: 'test';
        // An emptied OPS secret decrypts to '' (not null), hence `filled()`:
        // the config/env fallback must still apply for freshly installed apps.
        $secretKey = filled($this->settings->stripeSecretKey)
            ? (string) $this->settings->stripeSecretKey
            : (string) (config('services.stripe.secret_key') ?? '');

        if (blank($secretKey)) {
            return ConnectionProbeResult::failure(
                provider: $this->provider(),
                environment: $environment,
                durationMs: $this->duration($startedAt),
                message: 'La clé secrète Stripe n’est pas configurée.',
            );
        }

        // Guard against a test key pasted while the live mode is selected and
        // the opposite: Stripe would answer, but in the wrong account mode.
        $isTestKey = str_starts_with($secretKey, 'sk_test_') || str_starts_with($secretKey, 'rk_test_');
        $isLiveKey = str_starts_with($secretKey, 'sk_live_') || str_starts_with($secretKey, 'rk_live_');

        if (($environment === 'live' && $isTestKey) || ($environment === 'test' && $isLiveKey)) {
            return ConnectionProbeResult::failure(
                provider: $this->provider(),
                environment: $environment,
                durationMs: $this->duration($startedAt),
                message: 'La clé fournie ne correspond pas au mode test/live sélectionné.',
            );
        }

        try {
            Stripe::setApiKey($secretKey);
            Balance::retrieve();

            return ConnectionProbeResult::success(
                provider: $this->provider(),
                environment: $environment,
                durationMs: $this->duration($startedAt),
                message: 'Stripe répond correctement.',
            );
        } catch (Throwable) {
            return ConnectionProbeResult::failure(
                provider: $this->provider(),
                environment: $environment,
                durationMs: $this->duration($startedAt),
                message: 'Stripe a refusé la vérification de connexion.',
            );
        }
    }

    private function duration(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
