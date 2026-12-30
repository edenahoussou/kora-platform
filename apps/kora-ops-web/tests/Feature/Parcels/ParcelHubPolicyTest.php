<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\Parcels\Models\ParcelHub;
use Database\Seeders\KoraBusRolePermissionSeeder;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

test('the policy lets only the operations director and the administrator manage locations', function (string $role, bool $allowed): void {
    $hub = apiParcelScenario()['origin'];
    $user = User::factory()->create()->assignRole($role);

    expect($user->can('create', ParcelHub::class))->toBe($allowed);
    foreach (['update', 'archive', 'delete'] as $ability) {
        expect($user->can($ability, $hub))->toBe($allowed);
    }
})->with([
    ['operations_director', true], ['system_admin', true], ['agency_agent', false], ['agency_manager', false],
    ['commercial_director', false], ['daf', false], ['general_management', false], ['passenger', false],
]);

test('an inactive account manages no location', function (): void {
    $route = apiParcelScenario();
    $route['ops']->forceFill(['status' => UserStatus::Suspended])->save();

    expect($route['ops']->can('create', ParcelHub::class))->toBeFalse()
        ->and($route['ops']->can('update', $route['origin']))->toBeFalse()
        ->and($route['ops']->can('archive', $route['origin']))->toBeFalse()
        ->and($route['ops']->can('delete', $route['origin']))->toBeFalse();
});

test('creating, editing and archiving are refused without the right', function (): void {
    $route = apiParcelScenario();
    $hub = $route['origin'];
    $payload = ['agency_uuid' => $hub->agency->uuid, 'stop_uuid' => $route['originStop']->uuid, 'enabled' => true];
    $this->actingAs($route['agent'], 'web');

    $this->putJson('/parcels/data/hubs', $payload)->assertForbidden();
    $this->putJson('/parcels/data/hubs', $payload + ['hub_uuid' => $hub->uuid])->assertForbidden();
    $this->postJson('/parcels/data/hubs/'.$hub->uuid.'/archive')->assertForbidden();

    expect($hub->refresh()->isActive())->toBeTrue();
    $this->getJson('/parcels/data/configuration')->assertOk()->assertJsonPath('data.permissions.canCreateHubs', false);
});
