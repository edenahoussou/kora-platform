<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\OAuthProvider;
use App\Modules\IdentityAccess\Services\OAuthProviderConfigurator;
use App\Modules\Settings\Contracts\SettingsCoordinator;
use App\Modules\Settings\Data\SettingsGroup;
use App\Modules\Settings\DTO\IntegrationsSettingsUpdate;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    config([
        'services.facebook' => [
            'client_id' => 'env-facebook-id',
            'client_secret' => 'env-facebook-secret',
            'redirect' => '/api/v1/auth/oauth/facebook/callback',
        ],
        'services.tiktok' => [
            'client_id' => 'env-tiktok-key',
            'client_secret' => 'env-tiktok-secret',
            'redirect' => '/api/v1/auth/oauth/tiktok/callback',
        ],
    ]);
});

function oauthSettingsAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('system_admin');

    return $admin;
}

it('lets the administrator store facebook and tiktok credentials with the secrets encrypted', function (): void {
    $admin = oauthSettingsAdmin();

    app(SettingsCoordinator::class)->update(
        SettingsGroup::Integrations,
        new IntegrationsSettingsUpdate([
            'facebookOauthClientId' => 'ops-facebook-id',
            'facebookOauthClientSecret' => 'ops-facebook-secret',
            'facebookOauthRedirect' => '/api/v1/auth/oauth/facebook/callback',
            'tiktokOauthClientId' => 'ops-tiktok-key',
            'tiktokOauthClientSecret' => 'ops-tiktok-secret',
            'tiktokOauthRedirect' => '/api/v1/auth/oauth/tiktok/callback',
        ]),
        $admin,
    );

    $raw = DB::table('settings')
        ->where('group', 'integrations')
        ->where('name', 'integrations')
        ->value('payload');

    expect((string) $raw)
        ->not->toContain('ops-facebook-secret')
        ->not->toContain('ops-tiktok-secret');
});

it('prefers the admin values over the environment when both are present', function (): void {
    $admin = oauthSettingsAdmin();

    app(SettingsCoordinator::class)->update(
        SettingsGroup::Integrations,
        new IntegrationsSettingsUpdate([
            'facebookOauthClientId' => 'ops-facebook-id',
            'facebookOauthClientSecret' => 'ops-facebook-secret',
            'tiktokOauthClientId' => 'ops-tiktok-key',
            'tiktokOauthClientSecret' => 'ops-tiktok-secret',
        ]),
        $admin,
    );

    $configurator = app(OAuthProviderConfigurator::class);

    expect($configurator->isConfigured(OAuthProvider::Facebook))->toBeTrue()
        ->and($configurator->isConfigured(OAuthProvider::TikTok))->toBeTrue();

    $configurator->applyToSocialite(OAuthProvider::Facebook);

    expect(config('services.facebook.client_id'))->toBe('ops-facebook-id')
        ->and(config('services.facebook.client_secret'))->toBe('ops-facebook-secret');

    $configurator->applyToSocialite(OAuthProvider::TikTok);

    expect(config('services.tiktok.client_id'))->toBe('ops-tiktok-key')
        ->and(config('services.tiktok.client_secret'))->toBe('ops-tiktok-secret');
});

it('falls back to the environment when the administrator has not saved credentials', function (): void {
    $configurator = app(OAuthProviderConfigurator::class);

    $configurator->applyToSocialite(OAuthProvider::Facebook);

    expect($configurator->isConfigured(OAuthProvider::Facebook))->toBeTrue()
        ->and(config('services.facebook.client_id'))->toBe('env-facebook-id')
        ->and(config('services.facebook.client_secret'))->toBe('env-facebook-secret');
});

it('reports the configuration status without ever returning a secret', function (): void {
    $status = app(OAuthProviderConfigurator::class)->status();
    $payload = json_encode($status, JSON_THROW_ON_ERROR);

    expect($status['facebook'])->toHaveKeys(['label', 'configured', 'redirect', 'redirect_uri'])
        ->and($status['facebook']['configured'])->toBeTrue()
        ->and($payload)->not->toContain('env-facebook-secret')
        ->not->toContain('env-tiktok-secret')
        ->not->toContain('client_secret');
});

it('keeps the saved secret when the administrator submits a blank secret field', function (): void {
    $admin = oauthSettingsAdmin();
    $coordinator = app(SettingsCoordinator::class);

    $coordinator->update(
        SettingsGroup::Integrations,
        new IntegrationsSettingsUpdate([
            'facebookOauthClientId' => 'ops-facebook-id',
            'facebookOauthClientSecret' => 'ops-facebook-secret',
        ]),
        $admin,
    );

    $this->actingAs($admin)
        ->patch(route('administration.settings.integrations.update'), [
            'values' => [
                'facebookOauthClientId' => 'ops-facebook-id-rotated',
                'facebookOauthClientSecret' => '',
            ],
        ])
        ->assertRedirect();

    $settings = app(IntegrationsSettings::class);

    expect($settings->facebookOauthClientId)->toBe('ops-facebook-id-rotated')
        ->and($settings->facebookOauthClientSecret)->toBe('ops-facebook-secret')
        ->and(app(OAuthProviderConfigurator::class)->isConfigured(OAuthProvider::Facebook))->toBeTrue();
});
