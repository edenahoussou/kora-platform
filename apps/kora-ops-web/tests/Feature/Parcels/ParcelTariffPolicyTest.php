<?php

use App\Models\User;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Services\ParcelTariffPolicy;
use App\Modules\Parcels\Settings\ParcelTariffSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function tariffPolicyUser(string $role, ?Agency $agency = null): User
{
    return User::factory()->create(['agency_id' => $agency?->id])->assignRole($role);
}

/** @return array<string, mixed> */
function tariffPolicyPayload(array $overrides = []): array
{
    return array_merge([
        'engine_enabled' => false,
        'out_of_gauge_mode' => 'undecided',
        'arbitration_note' => null,
        'rules' => [],
    ], $overrides);
}

test('a freshly installed policy holds no figure and reports every pending arbitration', function (): void {
    $policy = app(ParcelTariffPolicy::class);
    $pending = collect($policy->pending())->pluck('key')->all();

    expect(ParcelTariffRule::query()->count())->toBe(0);
    expect(app(ParcelTariffSettings::class)->engineEnabled)->toBeFalse();
    expect($pending)->toContain('weight_tiers');
    expect($pending)->toContain('zone_multipliers');
    expect($pending)->toContain('value_surcharge');
    expect($pending)->toContain('customs_provision');
    expect($pending)->toContain('out_of_gauge_mode');
    expect($policy->ready())->toBeFalse();
});

test('a partly arbitrated policy still reports what is missing', function (): void {
    ParcelTariffRule::query()->create(['kind' => 'zone_multiplier', 'scope' => 'A', 'multiplier' => 1.1]);
    ParcelTariffRule::query()->create(['kind' => 'zone_multiplier', 'scope' => 'B', 'multiplier' => 1.2]);

    $pending = collect(app(ParcelTariffPolicy::class)->pending())->pluck('key')->all();

    expect($pending)->toContain('weight_tiers');
});

test('the policy refuses to be operational while a decision is missing', function (): void {
    app(ParcelTariffPolicy::class)->assertOperational();
})->throws(HttpException::class);

test('the administration screen exposes the policy, its catalogue and its pending decisions', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->getJson('/parcels/data/tariff-policy')
        ->assertSuccessful()
        ->assertJsonPath('data.values.engine_enabled', false)
        ->assertJsonPath('data.values.ready', false)
        ->assertJsonPath('data.values.out_of_gauge_mode', 'undecided')
        ->assertJsonPath('data.permissions.canManage', true)
        ->assertJsonPath('data.values.catalogue.zones', ['A', 'B', 'C'])
        ->assertJsonStructure(['data' => ['values' => ['rules' => ['weight_tier', 'zone_multiplier', 'value_surcharge', 'customs_provision', 'out_of_gauge']]]]);
});

test('an agency operator without the tariff permission cannot edit the policy', function (): void {
    $agent = tariffPolicyUser('agency_manager', Agency::factory()->create(['country' => 'BJ']));

    $this->actingAs($agent, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload())
        ->assertForbidden();
});

test('saving the policy stores only the arbitrated figures', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'rules' => [
                ['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 5000, 'amount_fcfa' => 1500],
                ['kind' => 'weight_tier', 'from_grams' => 5001, 'to_grams' => 15000, 'amount_fcfa' => 3000],
                ['kind' => 'zone_multiplier', 'scope' => 'A', 'multiplier' => 1.1],
                ['kind' => 'customs_provision', 'scope' => 'staple_food', 'basis_points' => 1500],
            ],
        ]))
        ->assertSuccessful()
        ->assertJsonPath('data.values.ready', false);

    expect(ParcelTariffRule::query()->count())->toBe(4);
    expect(ParcelTariffRule::query()->where('kind', 'weight_tier')->orderBy('from_grams')->pluck('amount_fcfa')->all())
        ->toBe([1500, 3000]);
    expect(app(ParcelTariffSettings::class)->engineEnabled)->toBeFalse();
});

test('saving again replaces the previous figures instead of piling them up', function (): void {
    $admin = tariffPolicyUser('system_admin');
    ParcelTariffRule::query()->create(['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 5000, 'amount_fcfa' => 1500]);

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'rules' => [['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 30000, 'amount_fcfa' => 2000]],
        ]))
        ->assertSuccessful();

    expect(ParcelTariffRule::query()->count())->toBe(1);
    expect(ParcelTariffRule::query()->first()->amount_fcfa)->toBe(2000);
});

test('the engine cannot be switched on while a decision is missing', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'engine_enabled' => true,
            'rules' => [
                ['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 5000, 'amount_fcfa' => 1500],
                ['kind' => 'zone_multiplier', 'scope' => 'A', 'multiplier' => 1.1],
            ],
        ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('engine_enabled');

    expect(app(ParcelTariffSettings::class)->engineEnabled)->toBeFalse();
});

test('overlapping weight tiers are rejected', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'rules' => [
                ['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 5000, 'amount_fcfa' => 1500],
                ['kind' => 'weight_tier', 'from_grams' => 4000, 'to_grams' => 15000, 'amount_fcfa' => 3000],
            ],
        ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('rules');
});

test('a basis-point rate above one hundred percent is rejected', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'rules' => [['kind' => 'customs_provision', 'scope' => 'staple_food', 'basis_points' => 15000]],
        ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('rules.0.basis_points');
});

test('an unknown rule kind is rejected', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->putJson('/parcels/data/tariff-policy', tariffPolicyPayload([
            'rules' => [['kind' => 'magic_rate', 'amount_fcfa' => 1000]],
        ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('rules.0.kind');
});
