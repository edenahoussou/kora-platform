<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\OtpChallengeStatus;
use App\Modules\IdentityAccess\Data\OtpPurpose;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\AuthOtpChallenge;
use App\Modules\IdentityAccess\Models\UserSocialAccount;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

function mockSocialiteUser(string $provider, string $providerId, ?string $email = null, ?string $name = null, ?string $avatar = null, ?string $nickname = null, array $raw = []): void
{
    // Un jeton d'identité Google porte l'application pour laquelle il est émis.
    $raw += $provider === 'google' ? ['aud' => 'google-test-client-id'] : [];

    $socialiteUser = (new SocialiteUser)
        ->setRaw($raw)
        ->map([
            'id' => $providerId,
            'nickname' => $nickname,
            'name' => $name,
            'email' => $email,
            'avatar' => $avatar,
            'avatar_original' => $avatar,
        ])
        ->setToken('fake-provider-token')
        ->setRefreshToken('fake-refresh-token')
        ->setExpiresIn(3600);

    $driver = Mockery::mock(SocialiteFactory::class);
    $driver->shouldReceive('userFromToken')
        ->with('fake-provider-token')
        ->andReturn($socialiteUser);

    Socialite::shouldReceive('driver')
        ->with($provider)
        ->andReturn($driver);
}

function oauthPayload(array $overrides = []): array
{
    return array_merge([
        'provider' => 'google',
        'provider_token' => 'fake-provider-token',
        'device_name' => 'iPhone 15 Pro',
        'platform' => 'ios',
        'device_fingerprint' => str_repeat('a', 24),
    ], $overrides);
}

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    // Identifiants de test : les trois fournisseurs sont considérés comme
    // configurés sauf lorsque le test les efface explicitement pour
    // vérifier le comportement « non configuré ».
    foreach (['google', 'facebook', 'tiktok'] as $provider) {
        config([
            "services.$provider.client_id" => $provider.'-test-client-id',
            "services.$provider.client_secret" => $provider.'-test-client-secret',
            "services.$provider.redirect" => "/api/v1/auth/oauth/$provider/callback",
        ]);
    }
});

it('creates a new user on first oauth login and returns a sanctum token', function (): void {
    mockSocialiteUser('google', 'google-123', 'aicha.hounkpe@gmail.com', 'Aïcha Hounkpè');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertCreated()
        ->assertJsonStructure([
            'data' => ['token', 'token_type', 'expires_at', 'user' => ['uuid', 'name', 'email', 'avatar_url', 'status', 'permissions'], 'device' => ['uuid', 'name', 'platform']],
        ])
        ->assertJsonPath('data.user.email', 'aicha.hounkpe@gmail.com')
        ->assertJsonPath('data.user.name', 'Aïcha Hounkpè')
        ->assertJsonPath('data.user.status', 'active');

    $user = User::query()->where('email', 'aicha.hounkpe@gmail.com')->firstOrFail();

    expect($user->hasRole('passenger'))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull();

    $account = UserSocialAccount::query()
        ->where('provider', 'google')
        ->where('provider_user_id', 'google-123')
        ->firstOrFail();

    expect($account->user_id)->toBe($user->id)
        ->and($account->name)->toBe('Aïcha Hounkpè');
});

it('logs in an existing user via a linked social account', function (): void {
    $user = User::factory()->create([
        'email' => 'serge@example.com',
        'status' => UserStatus::Active,
        'password' => Hash::make('password'),
    ]);
    $user->assignRole('passenger');

    UserSocialAccount::create([
        'user_id' => $user->id,
        'provider' => 'facebook',
        'provider_user_id' => 'fb-456',
        'name' => 'Serge Adjibade',
    ]);

    mockSocialiteUser('facebook', 'fb-456', 'serge@example.com', 'Serge Adjibade');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload([
        'provider' => 'facebook',
    ]))
        ->assertOk()
        ->assertJsonPath('data.user.uuid', $user->uuid);

    // Aucun doublon de compte social
    expect(UserSocialAccount::query()->where('provider', 'facebook')->where('provider_user_id', 'fb-456')->count())->toBe(1);
});

it('links a social account to an existing user with the same email', function (): void {
    $user = User::factory()->create([
        'email' => 'existing@example.com',
        'status' => UserStatus::Active,
        'password' => Hash::make('password'),
    ]);
    $user->assignRole('passenger');

    expect(UserSocialAccount::query()->count())->toBe(0);

    mockSocialiteUser('google', 'google-789', 'existing@example.com', 'Existing User');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertOk()
        ->assertJsonPath('data.user.uuid', $user->uuid);

    // Le compte social a été lié à l'utilisateur existant
    $account = UserSocialAccount::query()
        ->where('provider', 'google')
        ->where('provider_user_id', 'google-789')
        ->firstOrFail();

    expect($account->user_id)->toBe($user->id);
    expect(User::query()->where('email', 'existing@example.com')->count())->toBe(1);
});

it('unlocks a locked user account on oauth login', function (): void {
    $user = User::factory()->create([
        'email' => 'locked@example.com',
        'status' => UserStatus::Locked,
        'locked_until' => now()->addMinutes(30),
        'failed_pin_attempts' => 5,
        'password' => Hash::make('password'),
    ]);
    $user->assignRole('passenger');

    UserSocialAccount::create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_user_id' => 'google-locked',
        'name' => 'Locked User',
    ]);

    mockSocialiteUser('google', 'google-locked', 'locked@example.com', 'Locked User');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertOk();

    $user->refresh();

    expect($user->status)->toBe(UserStatus::Active)
        ->and($user->locked_until)->toBeNull()
        ->and($user->failed_pin_attempts)->toBe(0);
});

it('rejects a suspended user on oauth login', function (): void {
    $user = User::factory()->create([
        'email' => 'suspended@example.com',
        'status' => UserStatus::Suspended,
        'password' => Hash::make('password'),
    ]);
    $user->assignRole('passenger');

    UserSocialAccount::create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_user_id' => 'google-suspended',
        'name' => 'Suspended User',
    ]);

    mockSocialiteUser('google', 'google-suspended', 'suspended@example.com', 'Suspended User');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertForbidden()
        ->assertJsonPath('error.code', 'account_suspended');
});

it('rejects an invalid oauth token', function (): void {
    Socialite::shouldReceive('driver')
        ->with('google')
        ->andThrow(new Exception('Invalid token'));

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'invalid_oauth_token');
});

it('validates required fields and provider enum', function (string $field, mixed $value): void {
    $this->postJson('/api/v1/auth/oauth/token', oauthPayload([$field => $value]))
        ->assertJsonValidationErrorFor($field);
})->with([
    'provider missing' => ['provider', null],
    'provider invalid' => ['provider', 'twitter'],
    'provider_token missing' => ['provider_token', null],
    'device_name missing' => ['device_name', null],
    'platform invalid' => ['platform', 'windows'],
    'device_fingerprint too short' => ['device_fingerprint', 'short'],
]);

it('rejects account creation when provider returns no email', function (): void {
    mockSocialiteUser('google', 'google-no-email', null, 'No Email User');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'email_required')
        ->assertJsonPath('error.message', 'Votre compte social ne nous a pas transmis d\'adresse email. Vérifiez votre numéro de téléphone ou votre email pour continuer.');

    expect(User::query()->count())->toBe(0);
});

it('registers a trusted device on oauth login', function (): void {
    mockSocialiteUser('google', 'google-device', 'device@example.com', 'Device User');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload([
        'device_fingerprint' => str_repeat('b', 24),
    ]))
        ->assertCreated();

    $user = User::query()->where('email', 'device@example.com')->firstOrFail();

    expect($user->devices)->toHaveCount(1)
        ->and($user->devices->first()->trusted_at)->not->toBeNull();
});

it('creates a passenger account on a first facebook login', function (): void {
    mockSocialiteUser('facebook', 'fb-first-001', 'facebook.first@example.com', 'Awa Facebook');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'facebook']))
        ->assertCreated()
        ->assertJsonPath('data.user.email', 'facebook.first@example.com')
        ->assertJsonPath('data.user.status', 'active');

    $user = User::query()->where('email', 'facebook.first@example.com')->firstOrFail();

    expect($user->hasRole('passenger'))->toBeTrue()
        ->and(UserSocialAccount::query()->where('provider', 'facebook')->where('provider_user_id', 'fb-first-001')->count())->toBe(1);
});

it('creates a passenger account on a first tiktok login', function (): void {
    mockSocialiteUser('tiktok', 'tt-first-001', 'tiktok.first@example.com', 'Koffi TikTok');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok']))
        ->assertCreated()
        ->assertJsonPath('data.user.email', 'tiktok.first@example.com');

    $account = UserSocialAccount::query()
        ->where('provider', 'tiktok')
        ->where('provider_user_id', 'tt-first-001')
        ->firstOrFail();

    expect($account->user->hasRole('passenger'))->toBeTrue();
});

it('reconnects the same account twice without creating a duplicate', function (string $provider, string $providerId, string $email): void {
    mockSocialiteUser($provider, $providerId, $email, 'Reconnect User');

    $first = $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => $provider]))
        ->assertCreated()
        ->json('data.user.uuid');

    mockSocialiteUser($provider, $providerId, $email, 'Reconnect User');

    $second = $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => $provider]))
        ->assertOk()
        ->json('data.user.uuid');

    expect($second)->toBe($first)
        ->and(User::query()->where('email', $email)->count())->toBe(1)
        ->and(UserSocialAccount::query()->where('provider', $provider)->where('provider_user_id', $providerId)->count())->toBe(1);
})->with([
    'facebook' => ['facebook', 'fb-reconnect-001', 'fb.reconnect@example.com'],
    'tiktok' => ['tiktok', 'tt-reconnect-001', 'tt.reconnect@example.com'],
]);

it('rejects a tiktok profile without email with a business error', function (): void {
    mockSocialiteUser('tiktok', 'tt-no-email', null, 'TikTok Sans Email', null, 'sansemail');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'email_required');

    expect(User::query()->count())->toBe(0)
        ->and(UserSocialAccount::query()->count())->toBe(0);
});

it('returns an actionable error when the provider has no credentials', function (string $provider, string $label): void {
    // Aucun identifiant : ni en base, ni en environnement.
    config([
        "services.$provider.client_id" => null,
        "services.$provider.client_secret" => null,
    ]);

    Socialite::shouldReceive('driver')->never();

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => $provider]))
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'provider_not_configured')
        ->assertJsonPath('error.provider', $provider)
        ->assertJsonPath('error.message', "La connexion avec $label n'est pas configurée sur cet environnement. Renseignez le Client ID et le Client secret dans KORA OPS → Paramétrage → Intégrations.");
})->with([
    'facebook' => ['facebook', 'Facebook'],
    'tiktok' => ['tiktok', 'TikTok'],
]);

it('maps a refused provider authorisation to a readable error', function (): void {
    Socialite::shouldReceive('driver')
        ->with('facebook')
        ->andThrow(new RuntimeException('Access denied by user'));

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'facebook']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'invalid_oauth_token');

    expect(User::query()->count())->toBe(0);
});

it('authenticates with facebook and tiktok using credentials saved from the administration page', function (string $provider, string $label): void {
    // Environnement vide : seule la configuration enregistrée par l'admin compte.
    config([
        "services.$provider.client_id" => null,
        "services.$provider.client_secret" => null,
    ]);

    $admin = User::factory()->create();
    $admin->assignRole('system_admin');

    // Avant toute saisie en admin : le fournisseur est bien considéré comme absent.
    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => $provider, 'device_name' => $label.' OPS']))
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'provider_not_configured');

    $this->actingAs($admin)
        ->patch(route('administration.settings.integrations.update'), [
            'values' => [
                $provider.'OauthClientId' => 'ops-'.$provider.'-id',
                $provider.'OauthClientSecret' => 'ops-'.$provider.'-secret',
                $provider.'OauthRedirect' => '/api/v1/auth/oauth/'.$provider.'/callback',
            ],
        ])
        ->assertRedirect();

    $this->get(route('administration.settings.integrations'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('snapshot.values.'.$provider.'OauthClientId', 'ops-'.$provider.'-id')
            ->where('snapshot.values.'.$provider.'OauthClientSecret', true),
        );

    mockSocialiteUser($provider, $provider.'-admin-account', 'admin.'.$provider.'@example.com', 'Compte '.$label);

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload([
        'provider' => $provider,
        'device_name' => $label.' OPS',
        'device_fingerprint' => str_repeat('b', 24),
    ]))
        ->assertCreated()
        ->assertJsonPath('data.user.email', 'admin.'.$provider.'@example.com');

    expect(config('services.'.$provider.'.client_id'))->toBe('ops-'.$provider.'-id')
        ->and(config('services.'.$provider.'.client_secret'))->toBe('ops-'.$provider.'-secret');
})->with([
    'facebook' => ['facebook', 'Facebook'],
    'tiktok' => ['tiktok', 'TikTok'],
]);

/** @return array{otp_challenge_uuid: string, verification_token: string} */
function verifiedRegistrationOtp(string $identifier): array
{
    $challenge = AuthOtpChallenge::query()->create([
        'identifier' => $identifier,
        'purpose' => OtpPurpose::Registration,
        'code_hash' => Hash::make('123456'),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(5),
        'verification_token_hash' => hash('sha256', 'jeton-verifie'),
        'status' => OtpChallengeStatus::Verified,
    ]);

    return ['otp_challenge_uuid' => $challenge->uuid, 'verification_token' => 'jeton-verifie'];
}

it('refuses a google token issued for another application', function (array $raw): void {
    $user = User::factory()->create(['email' => 'victime@example.com']);
    mockSocialiteUser('google', 'google-victime', 'victime@example.com', 'Victime', raw: $raw);

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'invalid_oauth_token');

    expect($user->tokens()->count())->toBe(0)->and(UserSocialAccount::query()->count())->toBe(0);
})->with([
    'autre application' => [['aud' => 'une-autre-application']],
    'jeton d acces sans audience' => [['aud' => null]],
]);

it('does not open an account from an email the provider has not verified', function (): void {
    $user = User::factory()->create(['email' => 'victime@example.com']);
    mockSocialiteUser('google', 'google-pirate', 'victime@example.com', 'Pirate', raw: ['aud' => 'google-test-client-id', 'email_verified' => false]);

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'email_required')
        ->assertJsonPath('error.next_action', 'verify_contact');

    expect($user->tokens()->count())->toBe(0);
});

it('creates a tiktok passenger once a phone is verified, then reconnects without otp', function (): void {
    mockSocialiteUser('tiktok', 'tt-sans-email', null, 'Awa TikTok');
    $otp = verifiedRegistrationOtp('+22997000001');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok']))
        ->assertUnprocessable()
        ->assertJsonPath('error.next_action', 'verify_contact');

    $first = $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok'] + $otp))
        ->assertCreated()
        ->assertJsonPath('data.user.phone', '+22997000001');

    $user = User::query()->sole();
    expect($user->hasRole('passenger'))->toBeTrue()
        ->and($user->email_verified_at)->toBeNull()
        ->and(UserSocialAccount::query()->sole()->token)->toBeNull();

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok']))
        ->assertOk()
        ->assertJsonPath('data.user.uuid', $first->json('data.user.uuid'));

    expect(User::query()->count())->toBe(1);
});

it('links tiktok to the existing account of the verified phone', function (): void {
    $user = User::factory()->create(['phone' => '+22997000002']);
    mockSocialiteUser('tiktok', 'tt-existant', null, 'Existant');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok'] + verifiedRegistrationOtp('+22997000002')))
        ->assertOk()
        ->assertJsonPath('data.user.uuid', $user->uuid);
});

it('refuses a wrong, replayed or incomplete otp proof', function (): void {
    mockSocialiteUser('tiktok', 'tt-otp', null, 'Otp');
    $otp = verifiedRegistrationOtp('+22997000003');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok', 'verification_token' => 'faux'] + $otp))
        ->assertUnprocessable()->assertJsonValidationErrorFor('verification_token');
    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok', 'otp_challenge_uuid' => $otp['otp_challenge_uuid']]))
        ->assertUnprocessable()->assertJsonValidationErrorFor('verification_token');
    expect(User::query()->count())->toBe(0);

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok'] + $otp))->assertCreated();
    UserSocialAccount::query()->delete();
    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok'] + $otp))
        ->assertUnprocessable()->assertJsonValidationErrorFor('verification_token');
});

it('keeps the otp usable and links nothing when the account is suspended', function (): void {
    User::factory()->create(['phone' => '+22997000004', 'status' => UserStatus::Suspended]);
    mockSocialiteUser('tiktok', 'tt-suspendu', null, 'Suspendu');

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider' => 'tiktok'] + verifiedRegistrationOtp('+22997000004')))
        ->assertForbidden();

    expect(UserSocialAccount::query()->count())->toBe(0)
        ->and(AuthOtpChallenge::query()->sole()->status)->toBe(OtpChallengeStatus::Verified);
});

it('verifies a real signed google identity token end to end', function (string $audience, int $status): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $jwks = ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test', 'n' => $encode($rsa['n']), 'e' => $encode($rsa['e'])]]];
    $idToken = JWT::encode([
        'iss' => 'https://accounts.google.com', 'aud' => $audience, 'sub' => 'google-reel', 'exp' => time() + 600,
        'email' => 'reel@example.com', 'email_verified' => true, 'name' => 'Client Réel',
    ], $pem, 'RS256', 'test');

    Socialite::driver('google')->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(200, [], (string) json_encode($jwks)),
    ]))]));

    $this->postJson('/api/v1/auth/oauth/token', oauthPayload(['provider_token' => $idToken]))->assertStatus($status);
})->with([
    'jeton KORA' => ['google-test-client-id', 201],
    'jeton d une autre application' => ['une-autre-application', 422],
]);
