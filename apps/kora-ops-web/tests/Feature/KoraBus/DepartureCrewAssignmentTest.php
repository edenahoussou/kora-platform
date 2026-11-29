<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\DepartureProgramme;
use App\Modules\Departures\Models\DepartureTemplateVersion;
use App\Modules\Departures\Models\PlannedDeparture;
use App\Modules\DynamicPricing\Models\Fare;
use Carbon\CarbonImmutable;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 09:00:00'));
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->actor = User::factory()->create();
    $this->actor->assignRole('operations_director');
    $this->line = Line::query()->create(['code' => 'CRW-01', 'name' => 'Cotonou → Lomé', 'type' => 'internationale', 'status' => 'active', 'estimated_duration_minutes' => 180]);
    $first = PhysicalStop::query()->create(['uuid' => (string) Str::uuid(), 'name' => 'Cotonou CR', 'city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active']);
    $last = PhysicalStop::query()->create(['uuid' => (string) Str::uuid(), 'name' => 'Lomé CR', 'city' => 'Lomé', 'country' => 'TG', 'status' => 'active']);
    $this->firstStop = $this->line->stops()->create(['uuid' => (string) Str::uuid(), 'physical_stop_id' => $first->id, 'name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'status' => 'active']);
    $this->lastStop = $this->line->stops()->create(['uuid' => (string) Str::uuid(), 'physical_stop_id' => $last->id, 'name' => 'Lomé', 'city' => 'Lomé', 'country' => 'TG', 'stop_order' => 2, 'km_from_origin' => 150, 'status' => 'active']);
    $this->bus = Bus::query()->create(['registration_number' => 'KORA-CRW', 'brand' => 'KORA', 'model' => 'Bus', 'seat_count' => 1, 'status' => 'active']);
    Seat::query()->create(['bus_id' => $this->bus->id, 'code' => '1A', 'type' => 'standard', 'sellable' => true, 'status' => 'active']);
    Fare::query()->create(['line_id' => $this->line->id, 'origin_stop_id' => $this->firstStop->id, 'destination_stop_id' => $this->lastStop->id, 'base_amount' => 5000, 'currency' => 'XOF', 'effective_from' => '2026-01-01', 'status' => 'active']);
});

function crewMember(string $role): User
{
    $user = User::factory()->create(['status' => 'active']);
    $user->assignRole($role);

    return $user;
}

function crewManualDeparture(object $test, string $date = '2026-09-08', string $status = 'scheduled'): Departure
{
    return Departure::query()->create([
        'line_id' => $test->line->id, 'bus_id' => $test->bus->id,
        'departure_date' => $date, 'departure_time' => '07:00', 'status' => $status,
    ]);
}

it('assigns the four crew positions on a manual departure', function (): void {
    $departure = crewManualDeparture($this);
    $driver = crewMember('bus_driver');
    $secondary = crewMember('bus_driver');
    $conductor = crewMember('conductor');
    $mechanic = crewMember('mechanic');

    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), [
        'driver_uuid' => $driver->uuid, 'secondary_driver_uuid' => $secondary->uuid,
        'conductor_uuid' => $conductor->uuid, 'mechanic_uuid' => $mechanic->uuid,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $departure->refresh();
    expect($departure->driver_id)->toBe($driver->id)
        ->and($departure->secondary_driver_id)->toBe($secondary->id)
        ->and($departure->conductor_id)->toBe($conductor->id)
        ->and($departure->mechanic_id)->toBe($mechanic->id);

    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), [
        'driver_uuid' => $driver->uuid, 'secondary_driver_uuid' => null, 'conductor_uuid' => null, 'mechanic_uuid' => null,
    ])->assertSessionHasNoErrors();

    expect($departure->refresh()->conductor_id)->toBeNull()->and($departure->driver_id)->toBe($driver->id);
});

it('rejects a person without the role or reused on two positions', function (): void {
    $departure = crewManualDeparture($this);
    $driver = crewMember('bus_driver');

    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), ['conductor_uuid' => $driver->uuid])
        ->assertSessionHasErrors('conductor_uuid');
    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), ['driver_uuid' => $driver->uuid, 'secondary_driver_uuid' => $driver->uuid])
        ->assertSessionHasErrors('secondary_driver_uuid');
});

it('refuses crew changes once the departure has left', function (): void {
    $departure = crewManualDeparture($this, status: 'departed');

    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), ['driver_uuid' => crewMember('bus_driver')->uuid])
        ->assertSessionHasErrors('crew');
    expect($departure->refresh()->driver_id)->toBeNull();
});

it('refuses a crew member already assigned to an overlapping departure', function (): void {
    $driver = crewMember('bus_driver');
    $otherBus = Bus::query()->create(['registration_number' => 'KORA-CRW2', 'brand' => 'KORA', 'model' => 'Bus', 'seat_count' => 1, 'status' => 'active']);
    Departure::query()->create(['line_id' => $this->line->id, 'bus_id' => $otherBus->id, 'driver_id' => $driver->id, 'departure_date' => '2026-09-08', 'departure_time' => '07:30', 'status' => 'scheduled']);
    $departure = crewManualDeparture($this);

    $this->actingAs($this->actor)->patch(route('departures.crew', $departure), ['driver_uuid' => $driver->uuid])
        ->assertSessionHasErrors();
    expect($departure->refresh()->driver_id)->toBeNull();
});

it('forbids crew assignment without departures.manage', function (): void {
    $departure = crewManualDeparture($this);
    $agent = User::factory()->create();
    $agent->assignRole('agency_agent');

    $this->actingAs($agent)->patch(route('departures.crew', $departure), ['driver_uuid' => crewMember('bus_driver')->uuid])->assertForbidden();
});

it('writes the crew on both the programmed occurrence and its published departure', function (): void {
    $slot = [
        'key' => (string) Str::uuid(), 'direction' => 'outbound', 'line_uuid' => $this->line->uuid,
        'timezone' => 'Africa/Porto-Novo', 'time' => '07:00', 'days' => [1], 'interval_weeks' => 1,
        'duration_minutes' => 180, 'preparation_minutes' => 0, 'bus_uuid' => $this->bus->uuid,
        'driver_uuid' => null, 'secondary_driver_uuid' => null, 'conductor_uuid' => null, 'mechanic_uuid' => null,
        'return_key' => null, 'return_day_offset' => 0, 'turnaround_minutes' => 30,
        'stops' => [
            ['stop_uuid' => $this->firstStop->uuid, 'arrival_minutes' => null, 'departure_minutes' => 0, 'timezone' => 'Africa/Porto-Novo'],
            ['stop_uuid' => $this->lastStop->uuid, 'arrival_minutes' => 180, 'departure_minutes' => null, 'timezone' => 'Africa/Lome'],
        ],
    ];
    $this->actingAs($this->actor)->post(route('programming.templates.store'), ['name' => 'Hebdo', 'revision' => 0, 'ready' => true, 'slots' => [$slot]])->assertRedirect();
    $version = DepartureTemplateVersion::query()->latest('id')->firstOrFail();
    $this->actingAs($this->actor)->post(route('programming.programmes.store'), [
        'name' => 'Septembre', 'version_uuid' => $version->uuid, 'starts_on' => '2026-09-07', 'ends_on' => '2026-09-13', 'horizon_days' => 30, 'exceptions' => [],
    ])->assertRedirect();
    $item = DepartureProgramme::query()->latest('id')->firstOrFail()->occurrences()->firstOrFail();
    $this->actingAs($this->actor)->postJson(route('programming.actions'), ['operation' => 'publish', 'items' => [['uuid' => $item->uuid, 'revision' => $item->revision]]])->assertOk();
    $item = PlannedDeparture::query()->findOrFail($item->id);
    $revision = $item->revision;
    $driver = crewMember('bus_driver');
    $mechanic = crewMember('mechanic');

    $this->actingAs($this->actor)->patch(route('departures.crew', $item->departure), ['driver_uuid' => $driver->uuid, 'mechanic_uuid' => $mechanic->uuid])
        ->assertSessionHasNoErrors();

    $item->refresh();
    expect($item->driver_id)->toBe($driver->id)
        ->and($item->mechanic_id)->toBe($mechanic->id)
        ->and($item->snapshot['driver_uuid'])->toBe($driver->uuid)
        ->and($item->is_exception)->toBeTrue()
        ->and($item->revision)->toBe($revision + 1)
        ->and($item->departure->driver_id)->toBe($driver->id)
        ->and($item->departure->mechanic_id)->toBe($mechanic->id);
});
