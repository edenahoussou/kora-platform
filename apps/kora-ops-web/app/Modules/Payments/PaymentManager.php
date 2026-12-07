<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Contracts\PaymentProvider;
use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\Providers\Fake\FakePaymentProvider;
use App\Modules\Payments\Providers\FedaPayAdapter;
use App\Modules\Payments\Providers\KKiaPayAdapter;
use App\Modules\Payments\Providers\MtnMomoAdapter;
use App\Modules\Payments\Providers\StripeAdapter;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Settings\Settings\WalletSettings;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Resolves the correct payment provider for a given method and provider key.
 *
 * Providers are registered in config/payments.php and lazily instantiated.
 */
class PaymentManager
{
    /** @var array<string, PaymentProvider> */
    private array $resolved = [];

    /**
     * @return array<string, class-string<PaymentProvider>>
     */
    private function providers(): array
    {
        return [
            'fedapay' => FedaPayAdapter::class,
            'mtn_momo' => MtnMomoAdapter::class,
            'kkiapay' => KKiaPayAdapter::class,
            'stripe' => StripeAdapter::class,
            'fake' => FakePaymentProvider::class,
        ];
    }

    public function resolve(string $provider): PaymentProvider
    {
        if (isset($this->resolved[$provider])) {
            return $this->resolved[$provider];
        }

        $providers = $this->providers();

        if (! isset($providers[$provider])) {
            throw new InvalidArgumentException("Payment provider [{$provider}] is not supported.");
        }

        return $this->resolved[$provider] = app($providers[$provider]);
    }

    /**
     * Resolve a provider by inspecting the webhook request path or payload.
     */
    public function resolveFromWebhook(string $providerKey): PaymentProvider
    {
        return $this->resolve($providerKey);
    }

    /**
     * Check if a provider is supported.
     */
    public function supports(string $provider): bool
    {
        return array_key_exists($provider, $this->providers());
    }

    /**
     * Return the public payment catalog consumed by mobile clients.
     *
     * @return array{country: string, countries: array<int, string>, currency: string, methods: array<int, array<string, mixed>>}
     */
    public function catalog(?string $country = null): array
    {
        $mobileMoneyProviders = [];
        $cardProviders = [];
        $countries = [];
        $walletSettings = app(WalletSettings::class);

        if ($this->isAvailable('mtn_momo')) {
            $mobileMoneyProviders[] = [
                'code' => 'mtn_momo',
                'label' => 'MTN MoMo',
                'enabled' => true,
                'networks' => $this->networksFor('mtn_momo'),
                'network_options' => $this->networkOptions('mtn_momo', $country),
                'countries' => ['BJ'],
                'requires' => ['phone', 'mobile_money_network'],
                'interaction' => 'push',
                'polling_interval_seconds' => 10,
                'verification' => 'server_verify',
            ];
            $countries[] = 'BJ';
        }

        if ($this->isAvailable('fedapay')) {
            $mobileMoneyProviders[] = [
                'code' => 'fedapay',
                'label' => 'FedaPay',
                'enabled' => true,
                'networks' => $this->networksFor('fedapay', $country),
                'network_options' => $this->networkOptions('fedapay', $country),
                'countries' => $this->countriesFor('fedapay'),
                'requires' => ['phone', 'mobile_money_network'],
                'interaction' => 'push_or_redirect',
                'polling_interval_seconds' => 10,
                'verification' => 'server_verify',
            ];
            $countries = array_merge($countries, $this->countriesFor('fedapay'));
        }

        if ($this->isAvailable('kkiapay')) {
            $kkiapayCountries = app(IntegrationsSettings::class)->kkiapayCountries;

            $mobileMoneyProviders[] = [
                'code' => 'kkiapay',
                'label' => 'KKiaPay',
                'enabled' => true,
                'networks' => $this->networksFor('kkiapay'),
                'network_options' => $this->networkOptions('kkiapay', $country),
                'countries' => $kkiapayCountries,
                'requires' => [],
                'interaction' => 'sdk_widget',
                'polling_interval_seconds' => 10,
                'verification' => 'server_verify',
            ];
            $countries = array_merge($countries, $kkiapayCountries);
        }

        // Card payments are exclusively settled by Stripe checkout. KKiaPay
        // and FedaPay are kept for Mobile Money only, so the card method is
        // enabled only when Stripe itself is configured and active.
        if ($this->isAvailable('stripe')) {
            $cardProviders[] = [
                'code' => 'stripe',
                'label' => 'Carte bancaire (Stripe)',
                'enabled' => true,
                'networks' => [],
                'countries' => [],
                'requires' => [],
                'interaction' => 'redirect',
                'polling_interval_seconds' => 10,
                'verification' => 'webhook_or_server_verify',
            ];
        }

        $countries = array_values(array_unique($countries));

        return [
            'country' => $countries[0] ?? 'BJ',
            'countries' => $countries,
            'currency' => app(GeneralSettings::class)->currency,
            'methods' => [
                [
                    'code' => 'mobile_money',
                    'label' => 'Mobile Money',
                    'enabled' => count($mobileMoneyProviders) > 0,
                    'providers' => $mobileMoneyProviders,
                ],
                [
                    'code' => 'card',
                    'label' => 'Carte bancaire',
                    'enabled' => count($cardProviders) > 0,
                    'providers' => $cardProviders,
                ],
                [
                    'code' => 'wallet',
                    'label' => 'Wallet KORA BUS',
                    'enabled' => $walletSettings->walletCashEnabled || $walletSettings->walletPointsEnabled,
                    'availability' => match (true) {
                        $walletSettings->walletCashEnabled => 'available',
                        $walletSettings->walletPointsEnabled => 'points_only',
                        default => 'disabled',
                    },
                    'providers' => [],
                    'requires' => ['wallet_amount'],
                    'capabilities' => [
                        'cash' => $walletSettings->walletCashEnabled,
                        'points' => $walletSettings->walletPointsEnabled,
                    ],
                    'min_points_amount' => $walletSettings->pointsMinSpend,
                    'point_value_fcfa' => $walletSettings->pointValueFcfa,
                ],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function countriesFor(string $provider): array
    {
        if ($provider === 'kkiapay') {
            return app(IntegrationsSettings::class)->kkiapayCountries;
        }

        return array_values(array_unique(array_map(
            fn (MobileMoneyNetwork $network): string => strtoupper($network->country()),
            MobileMoneyNetwork::cases(),
        )));
    }

    public function isAvailable(string $provider): bool
    {
        if (! $this->supports($provider) || $provider === 'fake') {
            return false;
        }

        $settings = app(IntegrationsSettings::class);

        $enabled = match ($provider) {
            'fedapay' => $settings->fedapayEnabled,
            'mtn_momo' => $settings->mtnMomoEnabled,
            'kkiapay' => $settings->kkiapayEnabled,
            'stripe' => $settings->stripeEnabled,
            default => false,
        };

        return $enabled && $this->hasCredentials($provider);
    }

    /**
     * Validate the selected provider/network before creating a local payment.
     * In automated tests the configured fake bindings are intentionally allowed.
     */
    public function assertAvailable(string $method, string $provider, ?string $network = null, ?string $country = null): void
    {
        if ($method === 'wallet') {
            $walletSettings = app(WalletSettings::class);

            if (! $walletSettings->walletCashEnabled && ! $walletSettings->walletPointsEnabled) {
                throw ValidationException::withMessages([
                    'method' => 'Le Wallet KORA BUS n’est pas encore activé.',
                ]);
            }

            return;
        }

        if (! in_array($method, ['mobile_money', 'card'], true)) {
            throw ValidationException::withMessages(['method' => 'Le mode de paiement n’est pas disponible dans l’application mobile.']);
        }

        if ($method === 'card' && in_array($provider, ['kkiapay', 'fedapay'], true)) {
            // Card acquiring failed repeatedly on the aggregators: Stripe is
            // now the single card provider, whatever the client sends.
            throw ValidationException::withMessages([
                'provider' => 'Le paiement par carte est traité uniquement par Stripe.',
            ]);
        }

        if (! $this->supports($provider) || ($provider !== 'fake' && ! $this->isAvailable($provider) && ! app()->environment('testing'))) {
            throw ValidationException::withMessages(['provider' => 'Ce fournisseur de paiement n’est pas configuré ou actif.']);
        }

        if ($method === 'card' && ! $this->resolve($provider)->supports($method, $provider)) {
            throw ValidationException::withMessages(['provider' => 'Ce fournisseur ne prend pas en charge le paiement par carte.']);
        }

        if ($method === 'mobile_money' && $provider === 'stripe') {
            // Stripe settles cards only: it must never collect Mobile Money.
            throw ValidationException::withMessages(['provider' => 'Ce fournisseur ne prend pas en charge ce mode de paiement.']);
        }

        if ($method !== 'mobile_money') {
            return;
        }

        $network = $network ?: ($provider === 'mtn_momo' ? MobileMoneyNetwork::MtnMomo->value : null);

        // KKiaPay collects the network inside its own widget; it stays optional.
        if ($provider === 'kkiapay') {
            if ($network !== null && ! in_array($network, $this->networksFor($provider, $country), true)) {
                throw ValidationException::withMessages(['mobile_money_network' => 'Sélectionnez un réseau Mobile Money compatible avec ce fournisseur.']);
            }

            return;
        }

        if ($network === null || ! in_array($network, $this->networksFor($provider, $country), true)) {
            throw ValidationException::withMessages(['mobile_money_network' => 'Sélectionnez un réseau Mobile Money compatible avec ce fournisseur.']);
        }
    }

    /**
     * @return array<int, string>
     */
    public function networksFor(string $provider, ?string $country = null): array
    {
        if ($provider === 'mtn_momo') {
            return [MobileMoneyNetwork::MtnMomo->value];
        }

        if ($provider === 'kkiapay') {
            $countries = array_map(
                'strtolower',
                app(IntegrationsSettings::class)->kkiapayCountries,
            );

            return array_values(array_map(
                fn (MobileMoneyNetwork $network): string => $network->value,
                array_filter(
                    MobileMoneyNetwork::cases(),
                    fn (MobileMoneyNetwork $network): bool => in_array($network->country(), $countries, true),
                ),
            ));
        }

        if ($provider === 'fedapay') {
            return $this->fedapayNetworks($country);
        }

        return [];
    }

    /**
     * FedaPay is collected per market: only the networks of the corridor
     * country are offered. Advertising the whole enum made the catalogue
     * promise networks the collection step rejects with a 422.
     *
     * @return array<int, string>
     */
    private function fedapayNetworks(?string $country = null): array
    {
        $country = strtolower($country ?: app(IntegrationsSettings::class)->fedapayDefaultPhoneCountry);

        return array_values(array_map(
            fn (MobileMoneyNetwork $network): string => $network->value,
            array_filter(
                MobileMoneyNetwork::cases(),
                fn (MobileMoneyNetwork $network): bool => $network->country() === $country,
            ),
        ));
    }

    /**
     * Catalogue labels per network so clients never render two identical
     * "MTN MoMo" rows for different countries.
     *
     * @return array<int, array{code: string, label: string, country: string}>
     */
    public function networkOptions(string $provider, ?string $country = null): array
    {
        return array_values(array_map(
            fn (string $code): array => [
                'code' => $code,
                'label' => MobileMoneyNetwork::from($code)->label(),
                'country' => strtoupper(MobileMoneyNetwork::from($code)->country()),
            ],
            $this->networksFor($provider, $country),
        ));
    }

    public function providerCurrency(string $provider): string
    {
        if ($provider === 'mtn_momo') {
            $settings = app(IntegrationsSettings::class);
            $environment = $settings->mtnMomoEnvironment;

            return $environment === 'production'
                ? $settings->mtnMomoProductionCurrency
                : $settings->mtnMomoSandboxCurrency;
        }

        return $provider === 'fedapay'
            ? app(IntegrationsSettings::class)->fedapayCurrency
            : app(GeneralSettings::class)->currency;
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function providerAmount(string $provider, int $amount, string $currency): array
    {
        $providerCurrency = $this->providerCurrency($provider);

        if ($providerCurrency === $currency || $this->resolve($provider) instanceof FakePaymentProvider) {
            return ['amount' => $amount, 'currency' => $providerCurrency];
        }

        if ($provider === 'mtn_momo') {
            // EUR is a sandbox protocol requirement, not a business FX rate.
            // Keep the numeric test amount unchanged and never convert customer fares.
            return ['amount' => $amount, 'currency' => $providerCurrency];
        }

        throw ValidationException::withMessages([
            'provider' => "La devise {$providerCurrency} n’est pas compatible avec la devise de la réservation {$currency}.",
        ]);
    }

    private function hasCredentials(string $provider): bool
    {
        $settings = app(IntegrationsSettings::class);

        return match ($provider) {
            'fedapay' => filled($settings->fedapaySecretKey),
            'mtn_momo' => filled($settings->mtnMomoSubscriptionKey)
                && filled($settings->mtnMomoUserId)
                && filled($settings->mtnMomoApiKey),
            'kkiapay' => filled($settings->kkiapayPublicKey)
                && filled($settings->kkiapayPrivateKey)
                && filled($settings->kkiapaySecretKey),
            'stripe' => filled($settings->stripeSecretKey),
            default => true,
        };
    }
}
