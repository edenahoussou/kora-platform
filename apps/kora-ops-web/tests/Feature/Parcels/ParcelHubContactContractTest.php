<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Parcels\Models\ParcelCorridor;
use App\Modules\Parcels\Models\ParcelHub;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function counterCorridor(): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create(['agency_id' => $originAgency->id, 'stop_id' => $originStop->id, 'enabled' => true]);
    $destination = ParcelHub::query()->create(['agency_id' => $destinationAgency->id, 'stop_id' => $destinationStop->id, 'enabled' => true]);
    $corridor = ParcelCorridor::query()->create([
        'origin_hub_id' => $origin->id,
        'destination_hub_id' => $destination->id,
        'enabled' => true,
    ]);

    $bus = Bus::query()->create([
        'registration_number' => 'HC-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);
    Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'conductor_id' => User::factory()->create()->assignRole('conductor')->id,
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $originStop->uuid],
            ['stop_uuid' => $destinationStop->uuid],
        ],
    ]);

    return compact('line', 'originStop', 'destinationStop', 'originAgency', 'destinationAgency', 'origin', 'destination', 'corridor');
}

test('corridors expose the counter contact block and fall back to the stop name', function (): void {
    $fixture = counterCorridor();

    $this->getJson('/api/v1/parcels/corridors')->assertOk()
        ->assertJsonPath('data.0.origin.name', $fixture['originStop']->name)
        ->assertJsonPath('data.0.origin.address', null)
        ->assertJsonPath('data.0.origin.phone', null)
        ->assertJsonPath('data.0.origin.hours.weekday', null)
        ->assertJsonPath('data.0.destination.hours.weekend', null);
});

test('a counter label distinguishes two hubs of the same city', function (): void {
    $fixture = counterCorridor();
    $fixture['origin']->update([
        'counter_label' => 'Guichet Dantokpa',
        'address' => 'Rue 12.045, Dantokpa',
        'phone' => '+229 97 00 00 01',
        'hours_weekday' => '08h00 – 19h00',
        'hours_weekend' => '09h00 – 14h00',
    ]);

    $this->getJson('/api/v1/parcels/corridors')->assertOk()
        ->assertJsonPath('data.0.origin.name', 'Guichet Dantokpa')
        ->assertJsonPath('data.0.origin.counter_label', 'Guichet Dantokpa')
        ->assertJsonPath('data.0.origin.address', 'Rue 12.045, Dantokpa')
        ->assertJsonPath('data.0.origin.phone', '+229 97 00 00 01')
        ->assertJsonPath('data.0.origin.hours.weekday', '08h00 – 19h00')
        ->assertJsonPath('data.0.origin.hours.weekend', '09h00 – 14h00');
});

test('a partner point lends its address and phone to the counter card', function (): void {
    $fixture = counterCorridor();
    $partner = Agency::factory()->create(['country' => 'BJ', 'kind' => 'partner']);
    $point = KoraPoint::query()->create([
        'agency_id' => $partner->id,
        'name' => 'Poste de Parakou',
        'address' => 'Avenue de la Gare',
        'phone' => '+229 96 11 22 33',
        'responsible_name' => 'Responsable Poste',
        'status' => 'active',
    ]);
    $fixture['destination']->update(['kora_point_id' => $point->id, 'kind' => ParcelHub::KIND_PARTNER_POINT, 'agency_id' => $partner->id]);

    $this->getJson('/api/v1/parcels/corridors')->assertOk()
        ->assertJsonPath('data.0.destination.address', 'Avenue de la Gare')
        ->assertJsonPath('data.0.destination.phone', '+229 96 11 22 33')
        ->assertJsonPath('data.0.destination.name', $fixture['destinationStop']->name);
});

test('the operator can save the counter contact block', function (): void {
    $fixture = counterCorridor();
    $ops = User::factory()->create()->assignRole('operations_director');

    $this->actingAs($ops)->putJson('/parcels/data/hubs', [
        'agency_uuid' => $fixture['originAgency']->uuid,
        'stop_uuid' => $fixture['originStop']->uuid,
        'enabled' => true,
        'counter_label' => 'Guichet central',
        'address' => 'Boulevard Saint-Michel',
        'phone' => '+229 97 44 55 66',
        'hours_weekday' => '07h30 – 20h00',
        'hours_weekend' => '08h00 – 13h00',
    ])->assertOk()
        ->assertJsonPath('data.counter_label', 'Guichet central')
        ->assertJsonPath('data.hours.weekend', '08h00 – 13h00');

    expect($fixture['origin']->fresh()->displayName())->toBe('Guichet central');
});
