<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Parcels\Models\ParcelHub;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/** A location of the origin city that no parcel references. */
function spareHub(array $route): ParcelHub
{
    return ParcelHub::query()->create([
        'agency_id' => Agency::factory()->create(['country' => 'BJ'])->id,
        'stop_id' => $route['originStop']->id, 'enabled' => true, 'counter_label' => 'Guichet en trop',
    ]);
}

function pendingParcelId($test, array $route): int
{
    Sanctum::actingAs($route['sender']);
    $uuid = $test->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');

    return (int) DB::table('parcels')->where('uuid', $uuid)->value('id');
}

test('both allowed roles delete a location that never served a parcel', function (string $role): void {
    $hub = spareHub(apiParcelScenario());

    $this->actingAs(User::factory()->create()->assignRole($role), 'web')
        ->deleteJson('/parcels/data/hubs/'.$hub->uuid)->assertNoContent();

    expect(ParcelHub::query()->whereKey($hub->id)->exists())->toBeFalse();
    $log = Activity::query()->where('description', 'parcel_hub_deleted')->sole();
    expect($log->properties->get('uuid'))->toBe($hub->uuid)
        ->and($log->properties->get('name'))->toBe('Guichet en trop');
})->with(['operations_director', 'system_admin']);

test('an archived location that never served is deletable', function (): void {
    $route = apiParcelScenario();
    $hub = spareHub($route);
    $hub->update(['enabled' => false, 'archived_at' => now()]);

    $this->actingAs($route['ops'], 'web')->deleteJson('/parcels/data/hubs/'.$hub->uuid)->assertNoContent();
});

test('any link to a parcel blocks the deletion', function (string $column): void {
    $route = apiParcelScenario();
    $hub = spareHub($route);
    DB::table('parcels')->where('id', pendingParcelId($this, $route))->update([$column => $hub->id]);

    $this->actingAs($route['ops'], 'web')->deleteJson('/parcels/data/hubs/'.$hub->uuid)
        ->assertConflict()->assertJsonPath('message', __('parcels.deposit_used_not_deletable'));

    expect(ParcelHub::query()->whereKey($hub->id)->exists())->toBeTrue();
})->with(['deposit_hub_id', 'destination_hub_id', 'custody_hub_id', 'inspection_hub_id']);

test('a parcel event alone blocks the deletion', function (): void {
    $route = apiParcelScenario();
    $hub = spareHub($route);
    $event = ParcelEvent::query()->where('parcel_id', pendingParcelId($this, $route))->firstOrFail();
    DB::table('parcel_events')->where('id', $event->id)->update(['hub_id' => $hub->id]);

    $this->actingAs($route['ops'], 'web')->deleteJson('/parcels/data/hubs/'.$hub->uuid)->assertConflict();
});

test('neither the current nor the replaced version of a location is deletable', function (): void {
    $route = apiParcelScenario();
    $current = spareHub($route);
    $previous = spareHub($route);
    $previous->forceFill(['replaced_at' => now(), 'replaced_by_id' => $current->id])->save();
    $this->actingAs($route['ops'], 'web');

    $this->deleteJson('/parcels/data/hubs/'.$current->uuid)->assertConflict();
    $this->deleteJson('/parcels/data/hubs/'.$previous->uuid)->assertConflict();
});

test('other roles and inactive accounts cannot delete a location', function (): void {
    $route = apiParcelScenario();
    $hub = spareHub($route);

    foreach (['agency_agent', 'agency_manager', 'commercial_director', 'daf', 'general_management'] as $role) {
        $this->actingAs(User::factory()->create()->assignRole($role), 'web')
            ->deleteJson('/parcels/data/hubs/'.$hub->uuid)->assertForbidden();
    }

    $route['ops']->forceFill(['status' => UserStatus::Suspended])->save();
    expect($route['ops']->can('delete', $hub))->toBeFalse()
        ->and(ParcelHub::query()->whereKey($hub->id)->exists())->toBeTrue();
});

test('the configuration tells which locations are deletable', function (): void {
    $route = apiParcelScenario();
    $hub = spareHub($route);
    pendingParcelId($this, $route);

    $hubs = collect($this->actingAs($route['ops'], 'web')->getJson('/parcels/data/configuration')->assertOk()->json('data.hubs'))->keyBy('uuid');
    expect($hubs[$hub->uuid])->toMatchArray(['can_update' => true, 'can_archive' => true, 'can_delete' => true, 'deletable' => true])
        ->and($hubs[$route['origin']->uuid])->toMatchArray(['can_delete' => true, 'deletable' => false]);

    $hubs = collect($this->actingAs($route['agent'], 'web')->getJson('/parcels/data/configuration')->assertOk()->json('data.hubs'));
    expect($hubs->pluck('can_delete')->unique()->all())->toBe([false]);
});
