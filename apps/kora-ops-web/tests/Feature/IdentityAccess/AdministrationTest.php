<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\RoleCategory;
use App\Modules\IdentityAccess\Data\UserDeviceStatus;
use App\Modules\IdentityAccess\Jobs\SendAccountWelcomeJob;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Services\OpsSessionGuard;
use App\Notifications\IdentityAccess\OtpCodeNotification;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function administrationUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('system_admin');

    return $user;
}

it('protects administration pages with dedicated permissions', function (): void {
    $user = User::factory()->create();
    $user->assignRole('agency_agent');

    $this->actingAs($user)->get(route('users'))->assertForbidden();
    $this->actingAs($user)->get(route('roles'))->assertForbidden();
});

it('lists users with filters and public identifiers only', function (): void {
    $admin = administrationUser();
    $target = User::factory()->create(['name' => 'Awa Administration']);
    $target->assignRole('operations_director');

    $this->actingAs($admin)
        ->get(route('users', ['q' => 'Awa']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('users')
            ->where('users.total', 1)
            ->where('users.data.0.uuid', $target->uuid)
            ->where('users.data.0.role.code', 'operations_director')
            ->missing('users.data.0.id')
            ->missing('users.data.0.role.id')
            ->where('permissions.canManage', true),
        );
});

it('creates an agency user with a temporary password and a welcome email instead of a registration otp', function (): void {
    Notification::fake();
    Queue::fake([SendAccountWelcomeJob::class]);
    $admin = administrationUser();
    $agency = Agency::query()->create([
        'code' => 'COT',
        'name' => 'Agence Cotonou',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);

    $response = $this->actingAs($admin)->post(route('users.store'), [
        'name' => 'Agent Créé',
        'email' => 'agent.created@example.com',
        'phone' => '97 00 00 01',
        'country_code' => 'BJ',
        'birth_date' => '1990-01-01',
        'status' => 'active',
        'agency_uuid' => $agency->uuid,
        'role' => 'agency_agent',
    ]);

    $response->assertRedirect(route('users', absolute: false));

    $user = User::query()->where('email', 'agent.created@example.com')->firstOrFail();
    $temporaryPassword = session()->get('inertia.flash_data')['temporaryPassword'] ?? null;

    expect($user->hasRole('agency_agent'))->toBeTrue()
        ->and($user->agency_id)->toBe($agency->id)
        ->and($user->phone)->toBe('+22997000001')
        ->and($user->must_change_password)->toBeTrue()
        ->and(Hash::check((string) $temporaryPassword, $user->password))->toBeTrue();

    Notification::assertNotSentTo($user, OtpCodeNotification::class);
    expect(session()->get('inertia.flash_data'))->not->toHaveKey('otpChallengeUuid');
    Queue::assertPushed(SendAccountWelcomeJob::class, fn (SendAccountWelcomeJob $job): bool => $job->userUuid === $user->uuid);
});

it('delays first web access until a suspended account is activated once', function (): void {
    Queue::fake([SendAccountWelcomeJob::class]);
    $admin = administrationUser();
    $data = [
        'name' => 'Utilisateur suspendu',
        'email' => 'suspended@example.test',
        'status' => 'suspended',
        'role' => 'operations_director',
    ];
    $this->actingAs($admin)->post(route('users.store'), $data)->assertRedirect();
    $user = User::query()->where('email', $data['email'])->sole();
    $initialHash = $user->password;

    expect($user->initial_web_access_pending)->toBeTrue();
    Queue::assertNotPushed(SendAccountWelcomeJob::class);

    $data['status'] = 'active';
    $this->patch(route('users.update', $user), $data)->assertRedirect();
    $this->patch(route('users.update', $user), $data)->assertRedirect();

    expect($user->refresh()->initial_web_access_pending)->toBeFalse()
        ->and($user->password)->not->toBe($initialHash)
        ->and($user->must_change_password)->toBeTrue();
    Queue::assertPushed(SendAccountWelcomeJob::class, 1);
});

it('reports a normalized phone duplicate on the user form', function (string $method): void {
    $admin = administrationUser();
    $existing = User::factory()->create(['phone' => '+2290197000001']);
    $target = User::factory()->create(['phone' => null]);
    $data = [
        'name' => 'Agent OPS',
        'email' => $target->email,
        'phone' => '01 97 00 00 01',
        'country_code' => 'BJ',
        'status' => 'active',
        'role' => 'operations_director',
    ];

    $this->actingAs($admin)->from(route('users'));
    $response = $method === 'create'
        ? $this->post(route('users.store'), [...$data, 'email' => 'new.ops@example.test'])
        : $this->patch(route('users.update', $target), $data);

    $response->assertRedirect(route('users', absolute: false))
        ->assertSessionHasErrors(['phone' => 'Ce numéro de téléphone est déjà associé à un compte.']);

    expect($target->refresh()->phone)->toBeNull();
    $this->assertDatabaseMissing('users', ['email' => 'new.ops@example.test']);

    $this->patch(route('users.update', $existing), [...$data, 'email' => $existing->email])
        ->assertSessionHasNoErrors();
    expect($existing->refresh()->phone)->toBe('+2290197000001');
})->with(['create', 'update']);

it('shares French validation errors for every user form field with Inertia', function (string $method): void {
    app()->setLocale('en');

    $admin = administrationUser();
    $target = User::factory()->create();
    $data = [
        'name' => '',
        'email' => 'adresse-invalide',
        'phone' => str_repeat('1', 33),
        'country_code' => 'B1',
        'birth_date' => now()->addDay()->toDateString(),
        'status' => 'locked',
        'role' => 'missing_role',
        'agency_uuid' => 'incorrect',
        'kora_point_organization_uuid' => 'incorrect',
    ];
    $errors = [
        'name' => 'Le nom complet est obligatoire.',
        'email' => 'Saisissez une adresse e-mail valide.',
        'phone' => 'Le numéro de téléphone ne doit pas dépasser 32 caractères.',
        'country_code' => 'Le code pays doit contenir exactement deux lettres.',
        'birth_date' => 'La date de naissance ne peut pas être dans le futur.',
        'status' => 'Sélectionnez le statut Actif ou Suspendu.',
        'role' => 'Sélectionnez un rôle web actif.',
        'agency_uuid' => 'Sélectionnez une agence existante et non archivée.',
        'kora_point_organization_uuid' => 'Sélectionnez une organisation KORA POINT active.',
    ];

    $this->actingAs($admin)->from(route('users'));
    $response = $method === 'create'
        ? $this->post(route('users.store'), $data)
        : $this->patch(route('users.update', $target), $data);

    $response->assertRedirect(route('users', absolute: false))
        ->assertSessionHasErrors($errors);

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('users'))
        ->assertInertia(fn (Assert $page) => $page->where('errors', $errors));
})->with(['create', 'update']);

it('rejects an agency role without an agency', function (): void {
    $admin = administrationUser();

    $this->from(route('users'))
        ->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Agent Sans Agence',
            'email' => 'agent.no-agency@example.com',
            'status' => 'active',
            'role' => 'agency_agent',
        ])
        ->assertRedirect(route('users', absolute: false))
        ->assertSessionHasErrors('agency_uuid');
});

it('archives and restores a user without deleting the record', function (): void {
    $admin = administrationUser();
    $target = User::factory()->create();
    $target->assignRole('agency_agent');
    $device = $target->devices()->create([
        'name' => 'P501',
        'platform' => 'android',
        'device_fingerprint_hash' => hash('sha256', 'device'),
        'status' => UserDeviceStatus::Active,
    ]);

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertRedirect();

    expect($target->refresh()->trashed())->toBeTrue()
        ->and($target->status->value)->toBe('suspended')
        ->and($device->refresh()->status)->toBe(UserDeviceStatus::Revoked);

    $this->actingAs($admin)
        ->post(route('users.restore', ['user' => $target->uuid]))
        ->assertRedirect();

    expect($target->refresh()->trashed())->toBeFalse()
        ->and($target->status->value)->toBe('suspended');
});

it('unlocks an active user and clears pin lock counters', function (): void {
    $admin = administrationUser();
    $target = User::factory()->create([
        'status' => 'locked',
        'failed_pin_attempts' => 5,
        'locked_until' => now()->addMinutes(10),
    ]);

    $this->actingAs($admin)
        ->post(route('users.unlock', ['user' => $target->uuid]))
        ->assertRedirect();

    expect($target->refresh()->status->value)->toBe('active')
        ->and($target->failed_pin_attempts)->toBe(0)
        ->and($target->locked_until)->toBeNull();
});

it('creates custom roles and updates their permission matrix', function (): void {
    $admin = administrationUser();

    $this->actingAs($admin)
        ->post(route('roles.store'), [
            'label' => 'Supervision agence',
            'description' => 'Accès de supervision.',
            'category' => RoleCategory::Agency->value,
            'permissions' => ['agencies.view', 'users.view'],
        ])
        ->assertRedirect(route('roles', absolute: false));

    $role = Role::query()->where('label', 'Supervision agence')->firstOrFail();

    expect($role->name)->toBe('custom_supervision_agence')
        ->and($role->is_system)->toBeFalse()
        ->and($role->permissions()->pluck('name')->all())->toBe(['agencies.view', 'users.view']);

    $this->actingAs($admin)
        ->put(route('roles.permissions.update', ['role' => $role->name]), [
            'permissions' => ['agencies.view', 'users.view', 'roles.view'],
        ])
        ->assertRedirect();

    expect($role->refresh()->permissions()->pluck('name')->sort()->values()->all())
        ->toBe(['agencies.view', 'roles.view', 'users.view']);
});

it('protects system admin role metadata and matrix', function (): void {
    $admin = administrationUser();
    $role = Role::query()->where('name', 'system_admin')->firstOrFail();

    $this->actingAs($admin)
        ->patch(route('roles.update', ['role' => $role->name]), [
            'label' => 'Renamed admin',
            'description' => null,
            'category' => 'central',
        ])
        ->assertUnprocessable();

    $this->actingAs($admin)
        ->put(route('roles.permissions.update', ['role' => $role->name]), [
            'permissions' => ['roles.view'],
        ])
        ->assertUnprocessable();
});

it('recognizes custom terrain roles in the ops guard only with departures permission', function (): void {
    $admin = administrationUser();
    $agency = Agency::query()->create([
        'code' => 'PAR',
        'name' => 'Agence Parakou',
        'city' => 'Parakou',
        'country' => 'BJ',
        'status' => 'active',
    ]);

    $this->actingAs($admin)->post(route('roles.store'), [
        'label' => 'Équipe terrain',
        'description' => null,
        'category' => 'terrain',
        'permissions' => ['departures.view'],
    ]);

    $role = Role::query()->where('label', 'Équipe terrain')->firstOrFail();
    $user = User::factory()->create(['agency_id' => $agency->id]);
    $user->assignRole($role);

    app(OpsSessionGuard::class)->assertUserAllowed($user);

    expect(true)->toBeTrue();
});
