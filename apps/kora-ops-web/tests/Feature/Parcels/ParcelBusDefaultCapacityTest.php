<?php

use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\BusComposition;
use App\Modules\BusNetwork\Models\BusModel;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Parcels\Services\ParcelTransport;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->withoutVite();
});

it('uses the bus default until the departure has its own capacity', function (): void {
    $fixture = apiParcelScenario();
    $departure = $fixture['departure'];
    $departure->bus->update(['default_parcel_capacity_grams' => 500_000]);
    $this->actingAs($fixture['ops'], 'web');

    $this->get('/departures/'.$departure->uuid)->assertInertia(fn (Assert $page) => $page
        ->where('parcelSoute.capacity_grams', 500_000)
        ->where('parcelSoute.capacity_source', 'bus')
        ->where('parcelSoute.remaining_grams', 500_000));

    $row = collect($this->getJson('/parcels/data/capacity?date='.$departure->departure_date->toDateString())->assertOk()->json('data.departures'))
        ->firstWhere('uuid', $departure->uuid);
    expect($row)->toMatchArray(['capacity_grams' => 500_000, 'capacity_source' => 'bus', 'available_grams' => 500_000, 'review_required' => false]);

    ParcelSouteBudget::query()->create(['departure_id' => $departure->id, 'bus_id' => $departure->bus_id, 'capacity_grams' => 120_000]);
    expect(app(ParcelTransport::class)->souteSummary($departure))
        ->toMatchArray(['capacity_grams' => 120_000, 'capacity_source' => 'departure']);
});

it('follows the replacement bus and never reuses the capacity of the former one', function (?int $default, ?string $source): void {
    $departure = apiParcelScenario()['departure'];
    ParcelSouteBudget::query()->create(['departure_id' => $departure->id, 'bus_id' => $departure->bus_id, 'capacity_grams' => 900_000]);
    $bus = Bus::query()->create(['registration_number' => 'REMPLACE', 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active', 'default_parcel_capacity_grams' => $default]);
    $departure->update(['bus_id' => $bus->id]);

    expect(app(ParcelTransport::class)->souteSummary($departure->fresh()))
        ->toMatchArray(['capacity_grams' => $default, 'capacity_source' => $source]);
})->with([[200_000, 'bus'], [0, 'bus'], [null, null]]);

it('makes a paid parcel assignable up to the bus default only', function (int $default, bool $eligible): void {
    $fixture = apiParcelScenario();
    Bus::query()->update(['default_parcel_capacity_grams' => $default]);
    $parcel = apiCreatePaidParcel($this, $fixture, $fixture['agent'], $fixture['sender']);

    app(ParcelTransport::class)->ready($parcel, $fixture['agent']);

    $rows = collect(app(ParcelTransport::class)->assignmentOptions($parcel, $fixture['ops'])['itineraries']);

    expect($rows)->not->toBeEmpty()->and($rows->contains('eligible', true))->toBe($eligible);
})->with(['assez de place' => [5_000, true], 'trop lourd' => [4_999, false]]);

it('saves, keeps, clears and validates the default from the fleet form', function (): void {
    $fixture = apiParcelScenario();
    $this->actingAs($fixture['ops'], 'web');
    $bus = $fixture['departure']->bus;
    $payload = [
        'registration_number' => 'BJ 1234 RB',
        'bus_model_id' => BusModel::query()->create(['brand' => 'KORA', 'name' => 'Coach', 'default_seat_count' => 4, 'status' => 'active'])->id,
        'composition_id' => BusComposition::query()->create(['code' => 'T-4', 'name' => 'Test', 'seat_count' => 4, 'layout' => [['type' => 'standard', 'codes' => ['1A', '1B', '1C', '1D']]], 'status' => 'active'])->id,
        'status' => 'active',
    ];
    $bus->departures()->update(['bus_id' => Bus::query()->whereKeyNot($bus->id)->value('id')]);

    $this->put('/fleet/'.$bus->uuid, $payload + ['default_parcel_capacity_kg' => 450])->assertSessionHasNoErrors();
    expect($bus->fresh()->default_parcel_capacity_grams)->toBe(450_000);

    $this->put('/fleet/'.$bus->uuid, $payload)->assertSessionHasNoErrors();
    expect($bus->fresh()->default_parcel_capacity_grams)->toBe(450_000);

    foreach ([-1, 8001, 'beaucoup'] as $invalid) {
        $this->put('/fleet/'.$bus->uuid, $payload + ['default_parcel_capacity_kg' => $invalid])->assertSessionHasErrors('default_parcel_capacity_kg');
    }

    $this->put('/fleet/'.$bus->uuid, $payload + ['default_parcel_capacity_kg' => ''])->assertSessionHasNoErrors();
    expect($bus->fresh()->default_parcel_capacity_grams)->toBeNull();
});
