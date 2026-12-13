<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Parcels\Services\ParcelRouting;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Database\Seeders\ParcelTariffV2Seeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function routingHubPair(): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create(['agency_id' => $originAgency->id, 'stop_id' => $originStop->id, 'enabled' => true]);
    $destination = ParcelHub::query()->create(['agency_id' => $destinationAgency->id, 'stop_id' => $destinationStop->id, 'enabled' => true]);
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);
    $ops = User::factory()->create()->assignRole('operations_director');

    return compact('line', 'originStop', 'destinationStop', 'originAgency', 'destinationAgency', 'origin', 'destination', 'ops');
}

function routingDeparture(array $fixture, string $date, DepartureStatus $status, bool $reverse = false): Departure
{
    $bus = Bus::query()->create([
        'registration_number' => 'RT-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);
    $conductor = User::factory()->create()->assignRole('conductor');

    return Departure::query()->create([
        'line_id' => $fixture['line']->id,
        'bus_id' => $bus->id,
        'conductor_id' => $conductor->id,
        'departure_date' => $date,
        'departure_time' => '08:00',
        'status' => $status,
        'stop_times' => $reverse
            ? [
                ['stop_uuid' => $fixture['destinationStop']->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
                ['stop_uuid' => $fixture['originStop']->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
            ]
            : [
                ['stop_uuid' => $fixture['originStop']->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
                ['stop_uuid' => $fixture['destinationStop']->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
            ],
    ]);
}

test('routing keeps only future scheduled departures serving both stops in order', function (): void {
    $fixture = routingHubPair();
    $routing = app(ParcelRouting::class);

    $eligible = routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled, reverse: true);
    routingDeparture($fixture, now()->subDay()->toDateString(), DepartureStatus::Scheduled);
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Cancelled);

    $departures = $routing->departures($fixture['origin'], $fixture['destination']);
    expect($departures)->toHaveCount(1);
    expect($departures->first()->is($eligible))->toBeTrue();
});

test('a hub pair without an eligible departure is not proposed publicly', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled, reverse: true);

    $this->getJson('/api/v1/parcels/routes')->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.origin.uuid', $fixture['destination']->uuid)
        ->assertJsonPath('data.0.destination.uuid', $fixture['origin']->uuid);

    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/routing/departures?origin_hub_uuid='.$fixture['origin']->uuid.'&destination_hub_uuid='.$fixture['destination']->uuid)
        ->assertSuccessful()
        ->assertJsonCount(0, 'data.itineraries')
        ->assertJsonPath('data.horizon_days', 30);
});

test('routing availability endpoint exposes eligible departures and soute capacity', function (): void {
    $fixture = routingHubPair();
    $departure = routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    ParcelSouteBudget::query()->create(['departure_id' => $departure->id, 'bus_id' => $departure->bus_id, 'capacity_grams' => 30000]);

    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/routing/departures?origin_hub_uuid='.$fixture['origin']->uuid.'&destination_hub_uuid='.$fixture['destination']->uuid)
        ->assertSuccessful()
        ->assertJsonCount(1, 'data.itineraries')
        ->assertJsonPath('data.itineraries.0.legs.0.departure_uuid', $departure->uuid)
        ->assertJsonPath('data.itineraries.0.legs.0.capacity_grams', 30000)
        ->assertJsonPath('data.itineraries.0.legs.0.reserved_grams', 0)
        ->assertJsonPath('data.itineraries.0.legs.0.available_grams', 30000);
});

test('routing finds a connection at a shared physical stop without a parcel hub', function (): void {
    $fixture = routingHubPair();
    $transfer = PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(), 'name' => 'Gare de Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'status' => 'active',
    ]);
    $fixture['destinationStop']->update(['stop_order' => 3]);
    $firstTransferStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $fixture['line']->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon ligne 1', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 2,
        'km_from_origin' => 100, 'status' => 'active',
    ]);
    $secondLine = Line::query()->create([
        'uuid' => Str::uuid()->toString(), 'code' => 'L'.Str::random(6), 'name' => 'Bohicon - Parakou',
        'type' => 'nationale', 'status' => 'active',
    ]);
    $secondTransferStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $secondLine->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon ligne 2', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 1,
        'km_from_origin' => 0, 'status' => 'active',
    ]);
    $secondDestinationStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $secondLine->id,
        'physical_stop_id' => $fixture['destinationStop']->physical_stop_id,
        'name' => 'Parakou ligne 2', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2,
        'km_from_origin' => 320, 'status' => 'active',
    ]);

    $firstDeparture = routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    $firstDeparture->update(['stop_times' => [
        ['stop_uuid' => $fixture['originStop']->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
        ['stop_uuid' => $firstTransferStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 180],
    ]]);
    $bus = Bus::query()->create([
        'registration_number' => 'RT-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);
    $conductor = User::factory()->create()->assignRole('conductor');
    $secondDeparture = Departure::query()->create([
        'line_id' => $secondLine->id, 'bus_id' => $bus->id, 'conductor_id' => $conductor->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '14:00', 'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $secondTransferStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $secondDestinationStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 180],
        ],
    ]);

    $response = $this->actingAs($fixture['ops'], 'web')->getJson(
        '/parcels/data/routing/departures?origin_hub_uuid='.$fixture['origin']->uuid.'&destination_hub_uuid='.$fixture['destination']->uuid,
    )->assertSuccessful()->assertJsonCount(1, 'data.itineraries')
        ->assertJsonPath('data.itineraries.0.connections_count', 1)
        ->assertJsonPath('data.itineraries.0.legs.0.departure_uuid', $firstDeparture->uuid)
        ->assertJsonPath('data.itineraries.0.legs.1.departure_uuid', $secondDeparture->uuid)
        ->assertJsonPath('data.itineraries.0.legs.0.destination_city', 'Bohicon')
        ->assertJsonPath('data.itineraries.0.legs.1.origin_city', 'Bohicon');

    expect($response->json('data.itineraries.0.transfer_wait_minutes.0'))->toBe(180)
        ->and(ParcelHub::query()->whereRelation('stop', 'physical_stop_id', $transfer->id)->exists())->toBeFalse();
});

test('public route listing hides archived deposit locations', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);

    $this->getJson('/api/v1/parcels/routes')->assertSuccessful()->assertJsonCount(1, 'data');

    $fixture['origin']->update(['archived_at' => now(), 'enabled' => false]);

    $this->getJson('/api/v1/parcels/routes')->assertSuccessful()->assertJsonCount(0, 'data');
});

test('routing rejects an unsupported order of stops', function (): void {
    $fixture = routingHubPair();
    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/routing/departures?origin_hub_uuid='.$fixture['destination']->uuid.'&destination_hub_uuid='.$fixture['origin']->uuid)
        ->assertSuccessful()->assertJsonCount(0, 'data.itineraries');
});

test('the versioned quote respects the country covered by the fiscal provider', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    $this->seed(ParcelTariffV2Seeder::class);
    ParcelTariffVersion::query()->where('version_number', 2)->update(['status' => ParcelTariffVersionStatus::Published, 'effective_at' => now()]);
    $settings = app(IntegrationsSettings::class);
    $settings->emecfCountry = 'TG';
    $settings->save();
    $payload = [
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'weight_grams' => 5000,
    ];

    $counterAgent = User::factory()->create(['agency_id' => $fixture['originAgency']->id])->assignRole('agency_agent');
    $this->actingAs($counterAgent, 'web')->postJson('/parcels/data/quote', $payload)
        ->assertConflict()->assertJsonPath('message', __('parcels.fiscal_provider_unsupported'));
    $fixture['originAgency']->update(['country' => 'TG']);
    $this->postJson('/parcels/data/quote', $payload)
        ->assertConflict()->assertJsonPath('message', __('parcels.single_tax_rule_required'));

    TaxRule::query()->update(['scope' => 'TG']);
    $this->postJson('/parcels/data/quote', $payload)->assertOk();
});

test('one active deposit location is enough to list capacity and it reacts to bought tickets', function (): void {
    $fixture = routingHubPair();
    $fixture['destination']->update(['enabled' => false]);
    $today = today(app(GeneralSettings::class)->timezone);
    $date = $today->copy()->addDay()->toDateString();
    $departure = routingDeparture($fixture, $date, DepartureStatus::Scheduled);
    $index = '/parcels/data/capacity?date='.$date;
    $update = '/parcels/data/departures/'.$departure->uuid.'/capacity';

    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/capacity')
        ->assertSuccessful()
        ->assertJsonPath('data.date', $today->toDateString())
        ->assertJsonCount(0, 'data.departures');

    $this->getJson($index)
        ->assertSuccessful()
        ->assertJsonPath('data.departures.0.authorized_weight_grams', 8000000)
        ->assertJsonPath('data.departures.0.estimated_maximum_grams', null);

    $this->putJson($update, [
        'authorized_weight_grams' => 8000000,
        'empty_weight_grams' => 7000000,
        'capacity_grams' => 600000,
    ])->assertSuccessful();

    $this->getJson($index)
        ->assertSuccessful()
        ->assertJsonPath('data.departures.0.uuid', $departure->uuid)
        ->assertJsonPath('data.departures.0.estimated_maximum_grams', 640000)
        ->assertJsonPath('data.departures.0.available_grams', 600000)
        ->assertJsonMissingPath('data.departures.0.corridor_uuids');

    $reservation = Reservation::query()->create([
        'status' => 'held', 'total_amount' => 1500, 'currency' => 'XOF',
    ]);
    $passenger = $reservation->passengers()->create(['first_name' => 'Aya', 'last_name' => 'Saka']);
    $reservation->segments()->create([
        'departure_id' => $departure->id,
        'reservation_passenger_id' => $passenger->id,
        'seat_id' => $departure->bus->seats()->create(['code' => 'A1'])->id,
        'origin_stop_id' => $fixture['originStop']->id,
        'destination_stop_id' => $fixture['destinationStop']->id,
        'origin_stop_order' => 0,
        'destination_stop_order' => 1,
        'status' => ReservationSegmentStatus::Boarded,
    ]);

    $this->getJson($index)
        ->assertSuccessful()
        ->assertJsonPath('data.departures.0.expected_passengers', 1)
        ->assertJsonPath('data.departures.0.boarded_passengers', 1)
        ->assertJsonPath('data.departures.0.baggage_grams', 25000)
        ->assertJsonPath('data.departures.0.estimated_loaded_weight_grams', 7465000)
        ->assertJsonPath('data.departures.0.capacity_grams', 600000)
        ->assertJsonPath('data.departures.0.available_grams', 535000)
        ->assertJsonPath('data.departures.0.review_required', true);

    $this->putJson($update, [
        'authorized_weight_grams' => 8000000,
        'empty_weight_grams' => 7000000,
        'capacity_grams' => 600000,
    ])->assertUnprocessable()->assertJsonValidationErrors('capacity_grams');
});

test('capacity index requires the network permission', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    $viewer = User::factory()->create()->assignRole('kora_point_agent');

    $this->actingAs($viewer, 'web')
        ->getJson('/parcels/data/capacity')
        ->assertForbidden();
});

test('counter quotes and weighing use the effective version', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    $fixture['origin']->update(['supports_weighing' => true]);
    $agent = User::factory()->create(['agency_id' => $fixture['originAgency']->id])->assignRole('agency_agent');
    $input = [
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'weight_grams' => 10000,
        'declared_value' => 200000,
    ];
    $this->seed(ParcelTariffV2Seeder::class);

    $this->actingAs($agent, 'web')->postJson('/parcels/data/quote', $input)->assertConflict();
    $version = ParcelTariffVersion::query()->where('version_number', 2)->firstOrFail();
    $version->update(['status' => ParcelTariffVersionStatus::Published, 'effective_at' => now()->subDay(), 'published_at' => now()]);

    $this->getJson('/parcels/data/configuration')->assertOk()
        ->assertJsonPath('data.routes.0.destination_hub_uuid', $fixture['destination']->uuid)
        ->assertJsonMissingPath('data.corridors');
    $this->postJson('/parcels/data/quote', $input)->assertOk()
        ->assertJsonPath('data.tariff_version', 2)
        ->assertJsonPath('data.components.transport', 3000)
        ->assertJsonPath('data.components.value_surcharge', 6000)
        ->assertJsonPath('data.total', 9000);

    $uuid = $this->postJson('/parcels/data/intake', $input + [
        'sender_name' => 'Awa Test', 'sender_phone' => '+2290199000001',
        'recipient_name' => 'Dina Test', 'recipient_phone' => '+2290199000002',
        'contents' => 'Effets personnels', 'idempotency_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.uuid');

    $this->postJson('/parcels/data/'.$uuid.'/inspect', ['category' => 'allowed', 'weight_grams' => 16000])
        ->assertOk()->assertJsonPath('data.quote.total', 11000)
        ->assertJsonPath('data.quote.tariff_version', 2)
        ->assertJsonPath('data.quote.components.transport', 5000);
    $stored = Parcel::query()->where('uuid', $uuid)->firstOrFail();
    expect($stored->deposit_hub_id)->toBe($fixture['origin']->id)
        ->and($stored->destination_hub_id)->toBe($fixture['destination']->id)
        ->and($stored->charges()->sole()->tariff_version_id)->toBe($version->id);
});

test('the counter deposit stays identified when no destinations are available', function (): void {
    $fixture = routingHubPair();
    $fixture['origin']->update(['enabled' => false]);
    $counter = ParcelHub::query()->create([
        'agency_id' => $fixture['originAgency']->id,
        'stop_id' => $fixture['destinationStop']->id,
        'enabled' => true,
    ]);
    $agent = User::factory()->create(['agency_id' => $fixture['originAgency']->id])->assignRole('agency_agent');

    $this->actingAs($agent, 'web')
        ->getJson('/parcels/data/configuration')
        ->assertOk()
        ->assertJsonPath('data.counter.hub_uuid', $counter->uuid)
        ->assertJsonCount(0, 'data.routes');
});
