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
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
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

    activeParcelTariffForTest();
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);

    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');
    $sender = User::factory()->create(['phone' => '+2290191000000'])->assignRole('passenger');

    tariffDeparture($line->id, $originStop->uuid, $destinationStop->uuid);

    return compact('line', 'originStop', 'destinationStop', 'origin', 'destination', 'agent', 'sender');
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
    expect($parcel->goods_category)->toBe('personal_goods');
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

test('an out-of-gauge parcel uses the versioned catalogue instead of the standard weight tariff', function (): void {
    $fixture = tariffFixture('CI');
    Sanctum::actingAs($fixture['sender']);
    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'declared_value' => 120000,
        'goods_category' => 'personal_goods',
        'is_out_of_gauge' => true,
        'out_of_gauge_items' => [
            ['code' => 'MOTO-P', 'quantity' => 1, 'registration_number' => 'CI-456-BJ', 'fuel_drained' => true],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.out_of_gauge.is_out_of_gauge', true)
        ->assertJsonPath('data.out_of_gauge.items.0.code', 'MOTO-P');

    expect(Parcel::query()->count())->toBe(1);
});

test('an out-of-gauge parcel must select at least one catalogue item', function (): void {
    $fixture = tariffFixture('BJ');
    Sanctum::actingAs($fixture['sender']);

    $this->postJson('/api/v1/parcels', tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'is_out_of_gauge' => true,
        'out_of_gauge_items' => null,
    ]))->assertUnprocessable()->assertJsonValidationErrors(['out_of_gauge_items']);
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

test('passenger routes expose public pricing inputs once and hide inactive catalogue entries', function (): void {
    $fixture = tariffFixture('CI');
    ParcelGoodsCategoryRecord::query()->where('code', 'electronics_valuables')->update(['active' => false]);
    ParcelOutOfGaugeItem::query()->where('code', 'VELO')->update(['active' => false]);

    $response = $this->getJson('/api/v1/parcels/routes')->assertOk()
        ->assertJsonPath('data.0.origin.uuid', $fixture['origin']->uuid)
        ->assertJsonPath('data.0.destination.uuid', $fixture['destination']->uuid)
        ->assertJsonPath('data.0.international', true)
        ->assertJsonMissingPath('data.0.uuid');

    $categories = collect($response->json('meta.goods_categories'))->keyBy('code');
    $items = collect($response->json('meta.out_of_gauge_items'))->keyBy('code');
    expect($categories->keys()->all())->toContain('personal_goods')->not->toContain('electronics_valuables')
        ->and(array_keys($categories['personal_goods']))->toEqualCanonicalizing(['code', 'label'])
        ->and($items->has('VELO'))->toBeFalse()
        ->and(array_keys($items['MOTO-P']))->toEqualCanonicalizing(['code', 'label', 'requires_registration_number', 'requires_fuel_drained']);
});

test('both passenger operations reject obsolete or inconsistent pricing inputs', function (string $field): void {
    $fixture = tariffFixture();
    ParcelGoodsCategoryRecord::query()->where('code', 'personal_goods')->update(['active' => false]);
    $payload = tariffPayload([
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        $field => match ($field) {
            'corridor_uuid' => (string) Str::uuid(),
            'goods_category' => 'personal_goods',
            'out_of_gauge_items' => [['code' => 'VELO', 'quantity' => 1]],
        },
    ]);
    $this->postJson('/api/v1/parcels/quote', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    Sanctum::actingAs($fixture['sender']);
    $this->postJson('/api/v1/parcels', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Parcel::query()->count())->toBe(0);
})->with(['corridor_uuid', 'goods_category', 'out_of_gauge_items']);

test('a passenger uses the same cross-border declaration for quote and idempotent intake', function (): void {
    $fixture = tariffFixture('CI');
    $route = $this->getJson('/api/v1/parcels/routes')->assertOk()->json('data.0');
    $inputs = [
        'deposit_hub_uuid' => $route['origin']['uuid'],
        'destination_hub_uuid' => $route['destination']['uuid'],
        'weight_grams' => 3000,
    ];
    $this->postJson('/api/v1/parcels/quote', $inputs)->assertUnprocessable()->assertJsonValidationErrors('tariff');
    $inputs += ['declared_value' => 75000, 'goods_category' => 'personal_goods'];
    $this->postJson('/api/v1/parcels/quote', $inputs)->assertOk()
        ->assertJsonPath('data.estimated', true)
        ->assertJsonStructure(['data' => ['tariff_uuid', 'tariff_version', 'total', 'components' => ['transport', 'value_surcharge', 'customs_provision']]])
        ->assertJsonMissingPath('data.tariff_version_id');
    Sanctum::actingAs($fixture['sender']);
    $payload = tariffPayload($inputs);
    $uuid = $this->postJson('/api/v1/parcels', $payload)->assertCreated()
        ->assertJsonPath('data.declared_value', 75000)->assertJsonPath('data.goods_category', 'personal_goods')->json('data.uuid');
    $this->postJson('/api/v1/parcels', $payload)->assertOk()->assertJsonPath('data.uuid', $uuid);
    $this->postJson('/api/v1/parcels', ['declared_value' => 76000] + $payload)->assertConflict();
});
