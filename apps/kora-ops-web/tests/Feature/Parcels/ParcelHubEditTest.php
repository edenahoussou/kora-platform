<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelIntake;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/** A second stop of the origin city, where the Cotonou counter can move to. */
function movedStop(Stop $origin): Stop
{
    $physical = PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(), 'name' => 'Dantokpa', 'city' => 'Calavi', 'country' => 'BJ', 'status' => 'active',
    ]);

    return Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $origin->line_id, 'physical_stop_id' => $physical->id,
        'name' => 'Dantokpa', 'city' => 'Calavi', 'country' => 'BJ', 'stop_order' => 9, 'km_from_origin' => 5, 'status' => 'active',
    ]);
}

/** @return array<string, mixed> */
function hubEditPayload(ParcelHub $hub, Stop $stop, array $overrides = []): array
{
    return $overrides + [
        'hub_uuid' => $hub->uuid, 'agency_uuid' => $hub->agency->uuid, 'stop_uuid' => $stop->uuid, 'enabled' => true,
    ];
}

function createPendingParcel($test, array $route): string
{
    Sanctum::actingAs($route['sender']);

    return $test->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');
}

test('contact details are edited in place and returned to the dialog', function (): void {
    $route = apiParcelScenario();

    $this->actingAs($route['ops'], 'web')->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], $route['originStop'], [
        'counter_label' => 'Guichet A', 'address' => 'Rue 12', 'phone' => '+22901000000',
    ]))->assertOk()->assertJsonPath('data.uuid', $route['origin']->uuid);

    expect(ParcelHub::query()->count())->toBe(2);
    $this->getJson('/parcels/data/configuration')->assertOk()
        ->assertJsonFragment(['counter_label' => 'Guichet A', 'contact_address' => 'Rue 12', 'phone' => '+22901000000']);
});

test('an unused location changes stop without creating a version', function (): void {
    $route = apiParcelScenario();
    $stop = movedStop($route['originStop']);

    $this->actingAs($route['ops'], 'web')->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], $stop))
        ->assertOk()->assertJsonPath('data.uuid', $route['origin']->uuid);

    expect(ParcelHub::query()->count())->toBe(2)
        ->and($route['origin']->refresh()->stop_id)->toBe($stop->id);
});

test('parcels created before a stop change keep the information of that time', function (): void {
    $route = apiParcelScenario();
    $route['origin']->update(['counter_label' => 'Ancien guichet']);
    $uuid = createPendingParcel($this, $route);
    $stop = movedStop($route['originStop']);

    $newUuid = $this->actingAs($route['ops'], 'web')->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], $stop, [
        'counter_label' => 'Nouveau guichet',
    ]))->assertOk()->json('data.uuid');

    $old = $route['origin']->refresh();
    $new = ParcelHub::query()->where('uuid', $newUuid)->sole();
    expect($newUuid)->not->toBe($old->uuid)
        ->and($old->stop_id)->toBe($route['originStop']->id)
        ->and($old->counter_label)->toBe('Ancien guichet')
        ->and($old->replaced_by_id)->toBe($new->id)
        ->and($new->stop_id)->toBe($stop->id)
        ->and(ParcelHub::query()->active()->pluck('id')->all())->not->toContain($old->id);

    $this->actingAs($route['agent'], 'web')->getJson('/parcels/data/'.$uuid)->assertOk()->assertJsonPath('data.origin', 'Cotonou');
    // The list of resumable parcels of the new counter still shows the old ones.
    $this->getJson('/parcels/data?counter_hub='.$newUuid)->assertOk()->assertJsonPath('data.0.uuid', $uuid);
});

test('a pre-registered parcel is still resumed, weighed and paid after the counter moved', function (): void {
    $route = apiParcelScenario();
    $uuid = createPendingParcel($this, $route);
    $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->assertOk();

    $this->actingAs($route['agent'], 'web')->get('/record/parcel/guichet?preregistration='.$uuid)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('depositHub.uuid', $route['origin']->uuid));

    $this->getJson('/parcels/data?counter_hub='.$route['origin']->uuid)->assertOk()->assertJsonPath('data.0.uuid', $uuid);
    $this->postJson('/parcels/data/'.$uuid.'/inspect', ['weight_grams' => 5000, 'category' => 'allowed'])->assertOk();
    $this->postJson('/parcels/data/'.$uuid.'/pay', [
        'method' => 'cash', 'amount' => 1500, 'cash_received_amount' => 1500, 'idempotency_key' => (string) Str::uuid(),
    ])->assertSuccessful();
});

test('a paid parcel is still planned from its former stop', function (): void {
    $route = apiParcelScenario();
    $parcel = apiCreatePaidParcel($this, $route, $route['agent'], $route['sender']);
    $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->assertOk();

    if ($parcel->status === ParcelStatus::Registered) {
        $this->actingAs($route['agent'], 'web')->postJson('/parcels/data/'.$parcel->uuid.'/ready')->assertSuccessful();
        $this->actingAs($route['ops'], 'web');
    }

    $this->getJson('/parcels/data/'.$parcel->uuid.'/assignment-options')->assertOk()
        ->assertJsonPath('data.itineraries.0.legs.0.origin_stop.name', 'Cotonou');
});

test('a replaced location refuses new parcels and follows the closing of the current one', function (): void {
    $route = apiParcelScenario();
    createPendingParcel($this, $route);
    $newUuid = $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->json('data.uuid');

    Sanctum::actingAs($route['sender']);
    $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertConflict();

    $this->actingAs($route['ops'], 'web')->postJson('/parcels/data/hubs/'.$newUuid.'/archive')->assertOk();
    expect($route['origin']->refresh()->isArchived())->toBeTrue();
});

test('an intake holding locations read before a stop change is refused', function (): void {
    $route = apiParcelScenario();
    createPendingParcel($this, $route);
    $stale = ParcelHub::query()->findOrFail($route['origin']->id);
    $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->assertOk();

    expect(fn () => app(ParcelIntake::class)->createForDeposit($stale, $route['destination'], $route['agent'], [
        'idempotency_key' => (string) Str::uuid(), 'sender_name' => 'Sender', 'sender_phone' => '+2290191000000',
        'recipient_name' => 'Recipient', 'recipient_phone' => '+2290191000001', 'contents' => 'Books', 'weight_grams' => 5000,
    ], true))->toThrow(HttpException::class);
});

test('a location can move back to its former stop', function (): void {
    $route = apiParcelScenario();
    createPendingParcel($this, $route);
    $newUuid = $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->json('data.uuid');

    $current = ParcelHub::query()->where('uuid', $newUuid)->sole();
    $this->putJson('/parcels/data/hubs', hubEditPayload($current, $route['originStop']))->assertOk();

    expect($current->refresh()->stop_id)->toBe($route['originStop']->id);
});

test('edition refuses another agency, a replaced or archived location and unauthorised users', function (): void {
    $route = apiParcelScenario();
    createPendingParcel($this, $route);
    $payload = hubEditPayload($route['origin'], $route['originStop']);

    $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', ['agency_uuid' => $route['destination']->agency->uuid] + $payload)
        ->assertUnprocessable();

    $passenger = User::factory()->create()->assignRole('passenger');
    $this->actingAs($passenger, 'web')->putJson('/parcels/data/hubs', $payload)->assertForbidden();

    $this->actingAs($route['ops'], 'web')
        ->putJson('/parcels/data/hubs', hubEditPayload($route['origin'], movedStop($route['originStop'])))->assertOk();
    $this->putJson('/parcels/data/hubs', $payload)->assertConflict();

    $route['destination']->update(['archived_at' => now(), 'enabled' => false]);
    $this->putJson('/parcels/data/hubs', hubEditPayload($route['destination'], $route['destinationStop']))->assertConflict();
});
