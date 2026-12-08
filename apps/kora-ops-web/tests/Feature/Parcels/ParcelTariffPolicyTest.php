<?php

use App\Models\User;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Parcels\Services\ParcelTariffVersionManager;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Validation\ValidationException;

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
    $draft = app(ParcelTariffVersionManager::class)->describe()['selected_version'];
    ParcelGoodsCategoryRecord::query()->firstOrCreate(['code' => 'staple_food'], ['label' => 'Denrées', 'active' => true]);

    return array_merge([
        'version_uuid' => $draft['uuid'],
        'high_value_threshold_fcfa' => 300000,
        'rules' => [],
    ], $overrides);
}

test('a freshly installed draft is incomplete and has no effective price', function (): void {
    $policy = app(ParcelTariffVersionManager::class)->describe();

    expect(ParcelTariffRule::query()->count())->toBe(0)
        ->and(ParcelTariffVersion::effective())->toBeNull()
        ->and($policy['selected_version']['status'])->toBe('draft')
        ->and($policy['pending'])->not->toBeEmpty()
        ->and($policy['ready'])->toBeFalse();
});

test('a partly completed draft still reports missing weight tiers', function (): void {
    $payload = tariffPolicyPayload(['rules' => [['kind' => 'zone_multiplier', 'scope' => 'A', 'multiplier' => 1.1]]]);
    $manager = app(ParcelTariffVersionManager::class);
    $draft = $manager->saveDraft($payload, tariffPolicyUser('system_admin'));

    expect($manager->pending($draft)[0])->toStartWith('Poids');
});

test('an incomplete draft cannot become the effective grid', function (): void {
    $draft = tariffPolicyPayload()['version_uuid'];

    expect(fn () => app(ParcelTariffVersionManager::class)->publish($draft, null, tariffPolicyUser('system_admin')))
        ->toThrow(ValidationException::class);
    expect(ParcelTariffVersion::effective())->toBeNull();
});

test('the administration screen exposes the policy, its catalogue and its pending decisions', function (): void {
    $admin = tariffPolicyUser('system_admin');

    $this->actingAs($admin, 'web')
        ->getJson('/parcels/data/tariff-policy')
        ->assertSuccessful()
        ->assertJsonPath('data.values.selected_version.status', 'draft')
        ->assertJsonPath('data.values.ready', false)
        ->assertJsonPath('data.permissions.canManage', true)
        ->assertJsonPath('data.values.catalogue.zones', ['national', 'A', 'B', 'C'])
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
    expect(ParcelTariffVersion::effective())->toBeNull();
});

test('saving again replaces the previous figures instead of piling them up', function (): void {
    $admin = tariffPolicyUser('system_admin');
    app(ParcelTariffVersionManager::class)->saveDraft(tariffPolicyPayload([
        'rules' => [['kind' => 'weight_tier', 'from_grams' => 1, 'to_grams' => 5000, 'amount_fcfa' => 1500]],
    ]), $admin);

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

    $payload = tariffPolicyPayload();
    $this->actingAs($admin, 'web')
        ->postJson('/parcels/data/tariff-policy/publish', ['version_uuid' => $payload['version_uuid']])
        ->assertUnprocessable()->assertJsonValidationErrors('version_uuid');

    expect(ParcelTariffVersion::effective())->toBeNull();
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
        ->assertJsonValidationErrors('rules.1.from_grams');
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
