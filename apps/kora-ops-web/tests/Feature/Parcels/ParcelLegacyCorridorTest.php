<?php

use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

it('supports the passenger corridor, quote and idempotent intake flow alongside routes', function (): void {
    $route = apiParcelScenario();
    $current = $this->getJson('/api/v1/parcels/routes')->assertOk()->json('data.0');
    $legacy = $this->getJson('/api/v1/parcels/corridors')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    $uuid = $legacy['uuid'];
    expect(Str::isUuid($uuid))->toBeTrue()
        ->and($legacy)->toEqual(['uuid' => $uuid] + $current);
    $this->getJson('/api/v1/parcels/corridors')->assertJsonPath('data.0.uuid', $uuid);

    $hubs = ['deposit_hub_uuid' => $legacy['origin']['uuid'], 'destination_hub_uuid' => $legacy['destination']['uuid']];
    $quote = $this->postJson('/api/v1/parcels/quote', $hubs + ['weight_grams' => 5000])->assertOk();
    $this->postJson('/api/v1/parcels/quote', ['corridor_uuid' => $uuid, 'weight_grams' => 5000])
        ->assertOk()->assertJsonPath('data.total', $quote->json('data.total'))->assertJsonStructure(['data' => ['currency', 'net', 'tax']]);

    Sanctum::actingAs($route['sender']);
    $payload = apiParcelPayload($route, ['corridor_uuid' => $uuid]);
    $parcel = $this->postJson('/api/v1/parcels', $payload)->assertCreated()->json('data.uuid');
    $this->postJson('/api/v1/parcels', $payload)->assertOk()->assertJsonPath('data.uuid', $parcel);
    $this->assertDatabaseCount('parcels', 1);
});

it('rejects unknown, stale and conflicting corridor identifiers', function (): void {
    $route = apiParcelScenario();
    $uuid = $this->getJson('/api/v1/parcels/corridors')->assertOk()->json('data.0.uuid');
    $this->postJson('/api/v1/parcels/quote', ['corridor_uuid' => (string) Str::uuid(), 'weight_grams' => 5000])
        ->assertUnprocessable()->assertJsonValidationErrors('corridor_uuid');
    Sanctum::actingAs($route['sender']);
    $payload = apiParcelPayload($route, ['corridor_uuid' => $uuid, 'destination_hub_uuid' => (string) Str::uuid()]);
    $this->postJson('/api/v1/parcels', $payload)->assertUnprocessable()->assertJsonValidationErrors('corridor_uuid');
    $this->assertDatabaseCount('parcels', 0);
    $route['origin']->update(['enabled' => false]);
    $this->getJson('/api/v1/parcels/corridors')->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/parcels/quote', ['corridor_uuid' => $uuid, 'weight_grams' => 5000])
        ->assertUnprocessable()->assertJsonValidationErrors('corridor_uuid');
});

it('keeps intake private and refuses partial or reversed hub pairs', function (): void {
    $route = apiParcelScenario();
    $uuid = $this->getJson('/api/v1/parcels/corridors')->assertOk()->json('data.0.uuid');
    $this->postJson('/api/v1/parcels', apiParcelPayload($route, ['corridor_uuid' => $uuid]))->assertUnauthorized();

    $quote = ['corridor_uuid' => $uuid, 'weight_grams' => 5000];
    foreach ([
        ['deposit_hub_uuid' => $route['origin']->uuid],
        ['deposit_hub_uuid' => $route['destination']->uuid, 'destination_hub_uuid' => $route['origin']->uuid],
        ['corridor_uuid' => ['invalid']],
    ] as $invalid) {
        $this->postJson('/api/v1/parcels/quote', $invalid + $quote)
            ->assertUnprocessable()->assertJsonValidationErrors('corridor_uuid');
    }

    $this->assertDatabaseCount('parcels', 0);
});
