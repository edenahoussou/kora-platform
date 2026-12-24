<?php

use App\Models\User;
use App\Modules\Settings\Contracts\SettingsCoordinator;
use App\Modules\Settings\Data\SettingsGroup;
use App\Modules\Settings\DTO\IntegrationsSettingsUpdate;
use App\Modules\Settings\Services\DatabaseSettingsCoordinator;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('system_admin');
    $this->actingAs($this->admin);
});

/** @return array<string, mixed> */
function moovConfiguration(array $overrides = []): array
{
    return [
        'moovEnabled' => true,
        'moovUsername' => 'test-moov-user',
        'moovPassword' => 'not-a-real-password',
        'moovApiKey' => 'not-a-real-api-key',
        'moovSenderId' => 'KORAEXPRESS',
        'moovBaseUrl' => 'https://192.0.2.10:8443',
        ...$overrides,
    ];
}

function storeMoovConfiguration(User $admin, array $overrides = []): void
{
    app(SettingsCoordinator::class)->update(
        SettingsGroup::Integrations,
        new IntegrationsSettingsUpdate(moovConfiguration($overrides)),
        $admin,
    );
}

it('stores the Moov configuration with an IP address and masks the secrets', function (): void {
    storeMoovConfiguration($this->admin);

    app()->forgetInstance(IntegrationsSettings::class);
    $settings = app(IntegrationsSettings::class);

    foreach (moovConfiguration() as $property => $expected) {
        expect($settings->{$property})->toBe($expected);
    }

    $snapshot = app(SettingsCoordinator::class)->snapshot(SettingsGroup::Integrations);
    expect($snapshot->values['moovPassword'])->toBeTrue()
        ->and($snapshot->values['moovApiKey'])->toBeTrue();

    $stored = DB::table('settings')->whereIn('name', ['moovPassword', 'moovApiKey'])->pluck('payload')->implode('');
    expect($stored)->not->toContain('not-a-real');
});

it('refuses to enable Moov when a credential is missing', function (string $property): void {
    try {
        storeMoovConfiguration($this->admin, [$property => null]);
        $this->fail('Exception attendue');
    } catch (ValidationException $exception) {
        expect(implode(' ', array_keys($exception->errors())))->toContain($property);
    }
})->with(['moovUsername', 'moovPassword', 'moovApiKey']);

it('validates every integration setting so that none is silently dropped', function (): void {
    $rules = (new ReflectionMethod(DatabaseSettingsCoordinator::class, 'rules'))
        ->invoke(app(DatabaseSettingsCoordinator::class), SettingsGroup::Integrations);

    $properties = array_map(
        fn (ReflectionProperty $property): string => $property->getName(),
        array_filter(
            (new ReflectionClass(IntegrationsSettings::class))->getProperties(ReflectionProperty::IS_PUBLIC),
            fn (ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === IntegrationsSettings::class,
        ),
    );

    expect(array_values(array_diff($properties, array_keys($rules))))->toBe([]);
});

it('tells the administrator why Moov refused the test SMS', function (): void {
    storeMoovConfiguration($this->admin);
    Http::preventStrayRequests();
    Http::fake(['192.0.2.10:8443/*' => Http::response(
        '<EntryPoint><ErrorCode>22</ErrorCode><ErrorMessage>IP NON AUTORISEE</ErrorMessage></EntryPoint>',
    )]);

    $this->post(route('administration.settings.integrations.test-sms-moov'), ['phone' => '+2290164656548'])
        ->assertRedirect()
        ->assertInertiaFlash('toast.message', "Moov Africa a rejeté l'envoi du SMS (code 22 : IP NON AUTORISEE).");

    Http::assertSentCount(1);
});
