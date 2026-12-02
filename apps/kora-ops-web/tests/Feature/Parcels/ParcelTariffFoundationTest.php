<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Data\ParcelPricingZone;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelCorridor;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelZoneResolver;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/**
 * Builds a corridor between two hubs and returns the whole fixture.
 * The destination country drives the band, so it is the only knob.
 */
function tariffFixture(string $destinationCountry = 'BJ'): array
{
    [$line, $originStop] = lineWithStops();

    $destinationPhysical = PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => 'Destination '.Str::random(6),
        'city' => $destinationCountry === 'CI' ? 'Abidjan' : 'Parakou',
        'country' => $destinationCountry,
        'status' => 'active',
    ]);
    $destinationStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'physical_stop_id' => $destinationPhysical->id,
        'name' => 'Destination',
        'city' => $destinationPhysical->city,
        'country' => $destinationCountry,
        'stop_order' => 3,
        'km_from_origin' => 400,
        'status' => 'active',
    ]);

    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create([
        'agency_id' => $originAgency->id,
        'stop_id' => $originStop->id,
        'enabled' => true,
    ]);

    $destination = ParcelHub::query()->create([
        'agency_id' => Agency::factory()->create(['country' => $destinationCountry])->id,
        'stop_id' => $destinationStop->id,
        'enabled' => true,
    ]);

    $corridor = ParcelCorridor::query()->create([
        'origin_hub_id' => $origin->id,
        'destination_hub_id' => $destination->id,
        'enabled' => true,
    ]);
    $corridor->tariffs()->create([
        'base_amount' => 1500,
        'return_amount' => 600,
        'created_by' => User::factory()->create()->id,
    ]);
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);

    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');
    $sender = User::factory()->create(['phone' => '+2290191000000'])->assignRole('passenger');

    tariffDeparture($line->id, $originStop->uuid, $destinationStop->uuid);

    return compact('line', 'originStop', 'destinationStop', 'origin', 'destination', 'corridor', 'agent', 'sender');
}

function tariffDeparture(int $lineId, string $originStopUuid, string $destinationStopUuid): Departure
{
    $bus = Bus::query()->create([
        'registration_number' => 'TF-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);

    return Departure::query()->create([
        'line_id' => $lineId,
        'bus_id' => $bus->id,
        'conductor_id' => User::factory()->create()->assignRole('conductor')->id,
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [['stop_uuid' => $originStopUuid], ['stop_uuid' => $destinationStopUuid]],
    ]);
}

function tariffPayload(array $overrides = []): array
{
    return array_merge([
        'deposit_hub_uuid' => null,
        'destination_hub_uuid' => null,
        'idempotency_key' => (string) Str::uuid(),
        'sender_name' => 'Expéditeur Test',
        'sender_phone' => '+2290191000000',
        'recipient_name' => 'Destinataire Test',
        'recipient_phone' => '+2290191000001',
        'contents' => 'Effets personnels',
        'weight_grams' => 5000,
    ], $overrides);
}

test('a national parcel stores the declared value and goods category without any zone', function (): void {
    $fixture = tariffFixture('BJ');
    Sanctum::actingAs($fixture['sender']);

    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'declared_value' => 75000,
        'goods_category' => 'personal_goods',
    ]))
        ->assertCreated()
        ->assertJsonPath('data.declared_value', 75000)
        ->assertJsonPath('data.goods_category', 'personal_goods')
        ->assertJsonPath('data.pricing_zone', null)
        ->assertJsonPath('data.out_of_gauge.is_out_of_gauge', false);

    $parcel = Parcel::query()->latest('id')->firstOrFail();
    expect($parcel->declared_value)->toBe(75000);
    expect($parcel->goods_category?->value)->toBe('personal_goods');
    expect($parcel->pricing_zone)->toBeNull();
});

test('a cross-border parcel towards Côte d’Ivoire is tagged with zone C', function (): void {
    $fixture = tariffFixture('CI');
    Sanctum::actingAs($fixture['sender']);

    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'declared_value' => 250000,
        'goods_category' => 'electronics_valuables',
    ]))
        ->assertCreated()
        ->assertJsonPath('data.pricing_zone', 'C')
        ->assertJsonPath('data.goods_category', 'electronics_valuables');
});

test('an out-of-gauge parcel keeps its item and drops the distance band', function (): void {
    $fixture = tariffFixture('CI');
    $parcel = app(ParcelIntake::class)->createForDeposit(
        $fixture['origin'],
        $fixture['destination'],
        $fixture['agent'],
        tariffPayload([
            'declared_value' => 120000,
            'goods_category' => 'personal_goods',
            'is_out_of_gauge' => true,
            'out_of_gauge_item' => 'Vélo',
        ]),
        true,
    );

    expect($parcel->is_out_of_gauge)->toBeTrue();
    expect($parcel->out_of_gauge_item)->toBe('Vélo');
    expect($parcel->pricing_zone)->toBeNull();
});

test('an out-of-gauge parcel must name the item', function (): void {
    $fixture = tariffFixture('BJ');
    Sanctum::actingAs($fixture['sender']);

    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'is_out_of_gauge' => true,
    ]))->assertUnprocessable()->assertJsonValidationErrors(['out_of_gauge_item']);
});

test('a negative declared value is refused with a French message', function (): void {
    $fixture = tariffFixture('BJ');
    Sanctum::actingAs($fixture['sender']);

    $response = $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'declared_value' => -1,
    ]))->assertUnprocessable()->assertJsonValidationErrors(['declared_value']);

    expect($response->json('errors.declared_value.0'))->toContain('Valeur déclarée');
});

test('an unknown goods category is refused', function (): void {
    $fixture = tariffFixture('BJ');
    Sanctum::actingAs($fixture['sender']);

    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'goods_category' => 'luxury_cars',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['goods_category']);
});

test('the zone resolver follows the grid pairs and never bands a national route', function (): void {
    $resolver = app(ParcelZoneResolver::class);

    expect($resolver->forCountries('BJ', 'BJ'))->toBeNull();
    expect($resolver->forCountries('BJ', 'TG'))->toBe(ParcelPricingZone::A);
    expect($resolver->forCountries('TG', 'GH'))->toBe(ParcelPricingZone::A);
    expect($resolver->forCountries('GH', 'BJ'))->toBe(ParcelPricingZone::B);
    expect($resolver->forCountries('CI', 'BJ'))->toBe(ParcelPricingZone::C);
    expect($resolver->forCountries('CI', 'TG'))->toBe(ParcelPricingZone::C);
    expect($resolver->forCountries(null, 'BJ'))->toBeNull();
});
