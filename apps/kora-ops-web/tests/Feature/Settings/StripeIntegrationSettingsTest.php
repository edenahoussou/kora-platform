<?php

use App\Models\User;
use App\Modules\Payments\Providers\StripeAdapter;
use App\Modules\Settings\Contracts\SettingsCoordinator;
use App\Modules\Settings\Data\SettingsGroup;
use App\Modules\Settings\DTO\IntegrationsSettingsUpdate;
use App\Modules\Settings\Services\IntegrationConnectionProbeManager;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

afterEach(function (): void {
    ApiRequestor::setHttpClient(null);
    config()->set('services.stripe.secret_key', null);
});

function stripeAdministrator(): User
{
    $user = User::factory()->create();
    $user->assignRole('system_admin');

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function storeStripeSettings(array $overrides = []): void
{
    $admin = stripeAdministrator();

    app(SettingsCoordinator::class)->update(
        SettingsGroup::Integrations,
        new IntegrationsSettingsUpdate(array_merge([
            'stripeEnabled' => true,
            'stripePublishableKey' => 'pk_test_ops',
            'stripeSecretKey' => 'sk_test_ops',
            'stripeWebhookSecret' => 'whsec_ops',
            'stripeEnvironment' => 'test',
            'stripeSuccessUrl' => 'https://app.kora.test/paiement/carte/retour',
        ], $overrides)),
        $admin,
    );
}

it('masks the Stripe secrets on the integrations page but keeps the publishable key readable', function (): void {
    storeStripeSettings();

    $this->actingAs(stripeAdministrator())
        ->get(route('administration.settings.integrations'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('administration/settings')
            ->where('snapshot.values.stripePublishableKey', 'pk_test_ops')
            ->where('snapshot.values.stripeSecretKey', true)
            ->where('snapshot.values.stripeWebhookSecret', true)
            ->where('snapshot.values.stripeEnvironment', 'test')
            ->where('snapshot.sensitiveProperties', fn ($properties): bool => (function (array $list): bool {
                return in_array('stripeSecretKey', $list, true)
                    && in_array('stripeWebhookSecret', $list, true)
                    && ! in_array('stripePublishableKey', $list, true);
            })(collect($properties)->all())),
        );
});

it('prefers the OPS Stripe credentials over the environment fallback', function (): void {
    storeStripeSettings();
    config()->set('services.stripe.secret_key', 'sk_test_env');

    $adapter = app(StripeAdapter::class);
    $secret = (new ReflectionProperty(StripeAdapter::class, 'secretKey'))->getValue($adapter);

    expect($secret)->toBe('sk_test_ops');
});

it('falls back to the environment Stripe credentials when OPS has none', function (): void {
    config()->set('services.stripe.secret_key', 'sk_test_env');
    config()->set('services.stripe.webhook_secret', 'whsec_env');

    $adapter = app(StripeAdapter::class);

    expect((new ReflectionProperty(StripeAdapter::class, 'secretKey'))->getValue($adapter))->toBe('sk_test_env')
        ->and((new ReflectionProperty(StripeAdapter::class, 'webhookSecret'))->getValue($adapter))->toBe('whsec_env');
});

it('treats an emptied OPS secret as absent and keeps the environment fallback', function (): void {
    // A fresh install migrated from an .env with empty STRIPE_* keys stores an
    // empty (encrypted) secret, which decrypts to '' and not to null: the
    // fallback must therefore rely on `filled()`.
    $settings = app(IntegrationsSettings::class);
    $settings->stripeSecretKey = '';
    $settings->stripeWebhookSecret = '';
    $settings->save();

    config()->set('services.stripe.secret_key', 'sk_test_env');
    config()->set('services.stripe.webhook_secret', 'whsec_env');

    $adapter = app(StripeAdapter::class);

    expect((new ReflectionProperty(StripeAdapter::class, 'secretKey'))->getValue($adapter))->toBe('sk_test_env')
        ->and((new ReflectionProperty(StripeAdapter::class, 'webhookSecret'))->getValue($adapter))->toBe('whsec_env');
});

it('reports a successful Stripe connection probe without leaking the secret', function (): void {
    storeStripeSettings();
    $client = new FakeStripeHttpClient;
    $client->queueJson(['object' => 'balance', 'available' => [], 'pending' => []]);
    ApiRequestor::setHttpClient($client);

    $this->actingAs(stripeAdministrator())
        ->post(route('administration.settings.integrations.test', ['provider' => 'stripe']))
        ->assertRedirect();

    expect($client->requests)->toHaveCount(1)
        ->and($client->requests[0]['url'])->toEndWith('/v1/balance');

    $activity = Activity::query()
        ->where('event', 'settings.connection_tested')
        ->latest('id')
        ->firstOrFail();

    expect($activity->properties['provider'])->toBe('stripe')
        ->and($activity->properties['status'])->toBe('success')
        ->and((string) $activity->properties)->not->toContain('sk_test_ops');
});

it('fails the Stripe probe when the secret key does not match the selected mode', function (): void {
    storeStripeSettings(['stripeEnvironment' => 'live', 'stripeSecretKey' => 'sk_test_wrong_mode']);
    $client = new FakeStripeHttpClient;
    ApiRequestor::setHttpClient($client);

    $result = app(IntegrationConnectionProbeManager::class)->test('stripe');

    expect($result->status)->toBe('failed')
        ->and($result->safeMessage)->toContain('mode test/live')
        ->and($client->requests)->toBe([]);
});

it('fails the Stripe probe with an explicit message when no secret key is stored', function (): void {
    $result = app(IntegrationConnectionProbeManager::class)->test('stripe');

    expect($result->status)->toBe('failed')
        ->and($result->safeMessage)->toContain('clé secrète Stripe n’est pas configurée');
});

it('probes Stripe with the environment key when the OPS secret is empty', function (): void {
    config()->set('services.stripe.secret_key', 'sk_test_env');
    $client = new FakeStripeHttpClient;
    $client->queueJson(['object' => 'balance', 'available' => [], 'pending' => []]);
    ApiRequestor::setHttpClient($client);

    $result = app(IntegrationConnectionProbeManager::class)->test('stripe');

    expect($result->status)->toBe('success')
        ->and($client->requests[0]['url'])->toEndWith('/v1/balance')
        ->and((string) json_encode($result->toArray()))->not->toContain('sk_test_env');
});

it('rejects enabling Stripe without credentials, webhook secret or return URL', function (string $override, string $field): void {
    $admin = stripeAdministrator();

    $values = array_merge([
        'stripeEnabled' => true,
        'stripePublishableKey' => 'pk_test_ops',
        'stripeSecretKey' => 'sk_test_ops',
        'stripeWebhookSecret' => 'whsec_ops',
        'stripeEnvironment' => 'test',
        'stripeSuccessUrl' => 'https://app.kora.test/paiement/carte/retour',
    ], [$override => null]);

    $this->actingAs($admin)
        ->patch(route('administration.settings.integrations.update'), ['values' => $values])
        ->assertSessionHasErrors($field);

    expect(app(IntegrationsSettings::class)->stripeEnabled)->toBeFalse();
})->with([
    'secret key' => ['stripeSecretKey', 'stripeSecretKey'],
    'publishable key' => ['stripePublishableKey', 'stripeSecretKey'],
    'webhook secret' => ['stripeWebhookSecret', 'stripeWebhookSecret'],
    'success url' => ['stripeSuccessUrl', 'stripeSuccessUrl'],
]);
