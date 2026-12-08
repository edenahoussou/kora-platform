<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Models\Agency;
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
            ? [['stop_uuid' => $fixture['destinationStop']->uuid], ['stop_uuid' => $fixture['originStop']->uuid]]
            : [['stop_uuid' => $fixture['originStop']->uuid], ['stop_uuid' => $fixture['destinationStop']->uuid]],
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
        ->assertJsonCount(0, 'data');

    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/routing/departures?origin_hub_uuid='.$fixture['origin']->uuid.'&destination_hub_uuid='.$fixture['destination']->uuid)
        ->assertSuccessful()
        ->assertJsonCount(0, 'data.departures')
        ->assertJsonPath('data.horizon_days', 30);
});

test('routing availability endpoint exposes eligible departures and soute capacity', function (): void {
    $fixture = routingHubPair();
    $departure = routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    ParcelSouteBudget::query()->create(['departure_id' => $departure->id, 'bus_id' => $departure->bus_id, 'capacity_grams' => 30000]);

    $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/routing/departures?origin_hub_uuid='.$fixture['origin']->uuid.'&destination_hub_uuid='.$fixture['destination']->uuid)
        ->assertSuccessful()
        ->assertJsonCount(1, 'data.departures')
        ->assertJsonPath('data.departures.0.uuid', $departure->uuid)
        ->assertJsonPath('data.departures.0.capacity_grams', 30000)
        ->assertJsonPath('data.departures.0.reserved_grams', 0)
        ->assertJsonPath('data.departures.0.available_grams', 30000);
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
        ->assertConflict();
});

test('the versioned quote respects the country covered by the fiscal provider', function (): void {
    $fixture = routingHubPair();
    routingDeparture($fixture, now()->addDay()->toDateString(), DepartureStatus::Scheduled);
    $this->seed(ParcelTariffV2Seeder::class);
    ParcelTariffVersion::query()->where('version_number', 2)->update(['status' => 'published', 'effective_at' => now()]);
    $settings = app(IntegrationsSettings::class);
    $settings->emecfCountry = 'TG';
    $settings->save();
    $payload = [
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'weight_grams' => 5000,
    ];

    $this->actingAs($fixture['ops'], 'web')->postJson('/parcels/data/quote', $payload)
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
    $version->update(['status' => 'published', 'effective_at' => now()->subDay(), 'published_at' => now()]);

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
