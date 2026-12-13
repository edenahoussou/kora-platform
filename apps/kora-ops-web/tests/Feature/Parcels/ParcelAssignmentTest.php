<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Jobs\FiscalizeParcelInvoiceJob;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelAssignment;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelTransport;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->withoutVite();
    Queue::fake([FiscalizeParcelInvoiceJob::class]);
});

/** @return array<string, mixed> */
function assignmentFixture(): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create([
        'agency_id' => $originAgency->id, 'stop_id' => $originStop->id, 'enabled' => true,
    ]);
    $destination = ParcelHub::query()->create([
        'agency_id' => $destinationAgency->id, 'stop_id' => $destinationStop->id, 'enabled' => true,
    ]);
    $ops = User::factory()->create()->assignRole('operations_director');
    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');
    $receiver = User::factory()->create(['agency_id' => $destinationAgency->id])->assignRole('agency_agent');
    $conductor = User::factory()->create()->assignRole('conductor');
    activeParcelTariffForTest();
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);

    $bus = Bus::query()->create([
        'registration_number' => 'ASSIGN-'.Str::random(8), 'brand' => 'KORA',
        'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);
    $departure = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id, 'conductor_id' => $conductor->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '12:00',
        'status' => DepartureStatus::Boarding,
        'stop_times' => [
            ['stop_uuid' => $originStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $destinationStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    $second = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id, 'conductor_id' => $conductor->id,
        'departure_date' => now()->addDays(2)->toDateString(), 'departure_time' => '08:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $originStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $destinationStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    $reverse = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id, 'conductor_id' => $conductor->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '14:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $destinationStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $originStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    $session = CashSession::factory()->create(['agent_id' => $agent->id, 'agency_id' => $originAgency->id]);
    $ledger = CashLedger::factory()->create(['cash_session_id' => $session->id]);

    return compact(
        'line', 'originStop', 'destinationStop', 'originAgency', 'destinationAgency',
        'origin', 'destination', 'ops', 'agent', 'receiver', 'conductor',
        'bus', 'departure', 'second', 'reverse', 'session', 'ledger',
    );
}

/** @param array<string, mixed> $fixture */
function assignmentParcel(array $fixture, int $grams = 5000): Parcel
{
    return app(ParcelIntake::class)->createForDeposit($fixture['origin'], $fixture['destination'], $fixture['agent'], [
        'idempotency_key' => (string) Str::uuid(),
        'sender_name' => 'Assignment Sender',
        'sender_phone' => '+2290191000100',
        'recipient_name' => 'Assignment Recipient',
        'recipient_phone' => '+2290191000101',
        'contents' => 'Carton',
        'weight_grams' => $grams,
    ], true);
}

/** @param array<string, mixed> $fixture */
function payAndReady(TestCase $test, array $fixture, Parcel $parcel): void
{
    $web = '/parcels/data/'.$parcel->uuid;
    $test->actingAs($fixture['agent'], 'web')
        ->postJson($web.'/inspect', ['weight_grams' => $parcel->declared_grams, 'category' => 'allowed'])
        ->assertOk();
    $test->postJson($web.'/pay', [
        'method' => 'cash', 'amount' => 1500, 'cash_received_amount' => 1500,
        'idempotency_key' => (string) Str::uuid(),
    ])->assertSuccessful();
    $test->postJson($web.'/ready')->assertOk()->assertJsonPath('data.status', 'ready');
}

/** @param array<string, mixed> $fixture */
function approveCapacity(TestCase $test, array $fixture, Departure $departure, int $grams): void
{
    $test->actingAs($fixture['ops'], 'web')
        ->putJson('/parcels/data/departures/'.$departure->uuid.'/capacity', [
            'authorized_weight_grams' => 8_000_000,
            'empty_weight_grams' => 6_000_000,
            'capacity_grams' => $grams,
        ])
        ->assertOk();
}

it('refuses ready and assignment until the deposit charge is settled', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    $this->actingAs($fixture['ops'], 'web');
    $web = '/parcels/data/'.$parcel->uuid;
    $this->postJson($web.'/inspect', ['weight_grams' => 5000, 'category' => 'allowed'])->assertOk();
    $this->postJson($web.'/ready')->assertConflict();
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->postJson($web.'/assign', ['departure_uuid' => $fixture['departure']->uuid])->assertConflict();
    expect($parcel->refresh()->status)->toBe(ParcelStatus::Weighed);
});

it('never prepares or assigns a refused parcel', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    $this->actingAs($fixture['ops'], 'web');
    $web = '/parcels/data/'.$parcel->uuid;
    $this->postJson($web.'/inspect', ['weight_grams' => 5000, 'category' => 'weapon'])->assertOk()->assertJsonPath('data.status', 'refused');
    $this->postJson($web.'/ready')->assertConflict();
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->actingAs($fixture['ops'], 'web')
        ->postJson($web.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertConflict();
    expect($parcel->refresh()->status)->toBe(ParcelStatus::Refused)
        ->and($parcel->assignments()->count())->toBe(0);
});

it('rejects a departure whose stop order cannot serve the parcel route', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['reverse'], 5000);
    $this->postJson('/parcels/data/'.$parcel->uuid.'/assign', ['departure_uuid' => $fixture['reverse']->uuid])
        ->assertConflict();
});

it('locks hold capacity so two parcels cannot overbook the same departure', function (): void {
    $fixture = assignmentFixture();
    $first = assignmentParcel($fixture, 5000);
    $second = assignmentParcel($fixture, 1000);
    payAndReady($this, $fixture, $first);
    payAndReady($this, $fixture, $second);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->actingAs($fixture['ops'], 'web')
        ->postJson('/parcels/data/'.$first->uuid.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertOk();
    expect($first->refresh()->status)->toBe(ParcelStatus::Assigned);
    $this->postJson('/parcels/data/'.$second->uuid.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertConflict();

    $capacity = ParcelSouteBudget::query()->where('departure_id', $fixture['departure']->id)->firstOrFail()->capacity_grams;
    $reserved = ParcelAssignment::query()->where('departure_id', $fixture['departure']->id)
        ->whereNull('released_at')->join('parcels', 'parcels.id', '=', 'parcel_assignments.parcel_id')
        ->sum('parcels.weight_grams');
    expect($capacity)->toBe(5000)->and((int) $reserved)->toBe(5000);
});

it('moves a parcel to a single compatible departure and audits the release', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    approveCapacity($this, $fixture, $fixture['second'], 5000);
    $this->actingAs($fixture['ops'], 'web');
    $web = '/parcels/data/'.$parcel->uuid;
    $this->postJson($web.'/assign', ['departure_uuid' => $fixture['departure']->uuid])->assertOk();
    $this->postJson($web.'/assign', ['departure_uuid' => $fixture['second']->uuid])->assertOk();

    expect($parcel->refresh()->status)->toBe(ParcelStatus::Assigned)
        ->and($parcel->assignments()->whereNull('released_at')->count())->toBe(1)
        ->and($parcel->assignments()->whereNull('released_at')->firstOrFail()->departure_id)->toBe($fixture['second']->id)
        ->and($parcel->events()->where('kind', 'assignment_released')->count())->toBe(1);
});

it('releases capacity when the departure is cancelled and allows a new assignment', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    approveCapacity($this, $fixture, $fixture['second'], 5000);
    $this->actingAs($fixture['ops'], 'web');
    $web = '/parcels/data/'.$parcel->uuid;
    $this->postJson($web.'/assign', ['departure_uuid' => $fixture['departure']->uuid])->assertOk();
    $fixture['departure']->update(['status' => DepartureStatus::Cancelled]);

    expect($parcel->refresh()->status)->toBe(ParcelStatus::Ready)
        ->and($parcel->assignments()->whereNull('released_at')->count())->toBe(0)
        ->and($parcel->events()->where('kind', 'departure_cancelled')->count())->toBe(1);
    $this->postJson($web.'/assign', ['departure_uuid' => $fixture['second']->uuid])->assertOk();
});

it('exposes only compatible departures and server-derived hold capacity', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->getJson('/parcels/data/'.$parcel->uuid.'/assignment-options')
        ->assertOk()
        ->assertJsonPath('data.required_grams', 5000)
        ->assertJsonPath('data.itineraries.0.departure_uuids.0', $fixture['departure']->uuid)
        ->assertJsonPath('data.itineraries.0.eligible', true)
        ->assertJsonPath('data.itineraries.0.legs.0.available_grams', 5000);
});

it('reserves every leg of a connected itinerary atomically', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);

    $transfer = PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(), 'name' => 'Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'status' => 'active',
    ]);
    $fixture['destinationStop']->update(['stop_order' => 3]);
    $firstTransferStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $fixture['line']->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon 1', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 100, 'status' => 'active',
    ]);
    $fixture['departure']->update(['stop_times' => [
        ['stop_uuid' => $fixture['originStop']->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
        ['stop_uuid' => $firstTransferStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 180],
    ]]);

    $line = Line::query()->create([
        'uuid' => Str::uuid()->toString(), 'code' => 'L'.Str::random(6), 'name' => 'Bohicon - Parakou', 'type' => 'nationale', 'status' => 'active',
    ]);
    $transferStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $line->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon 2', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'status' => 'active',
    ]);
    $destinationStop = Stop::query()->create([
        'uuid' => Str::uuid()->toString(), 'line_id' => $line->id, 'physical_stop_id' => $fixture['destinationStop']->physical_stop_id,
        'name' => 'Parakou 2', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 320, 'status' => 'active',
    ]);
    $secondLeg = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $fixture['bus']->id, 'conductor_id' => $fixture['conductor']->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '17:00', 'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $transferStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $destinationStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    approveCapacity($this, $fixture, $secondLeg, 0);
    $this->actingAs($fixture['ops'], 'web');
    $body = ['departure_uuids' => [$fixture['departure']->uuid, $secondLeg->uuid]];

    $this->postJson('/parcels/data/'.$parcel->uuid.'/assign', $body)->assertConflict();
    expect($parcel->assignments()->count())->toBe(0);

    approveCapacity($this, $fixture, $secondLeg, 5000);
    $this->postJson('/parcels/data/'.$parcel->uuid.'/assign', $body)->assertOk();
    expect($parcel->assignments()->whereNull('released_at')->count())->toBe(2)
        ->and($parcel->itineraries()->where('status', 'confirmed')->firstOrFail()->legs()->count())->toBe(2);
});

it('moves an assigned parcel to loaded then in transit on departure', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->actingAs($fixture['ops'], 'web');
    $this->postJson('/parcels/data/'.$parcel->uuid.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertOk()->assertJsonPath('data.status', 'assigned');

    $terminal = TerminalP501::factory()->active()->create();
    app(ParcelTransport::class)->scan(
        $fixture['departure'], $fixture['conductor'], $terminal, $parcel->reference,
        $fixture['originStop']->uuid, true, now(), (string) Str::uuid(),
    );
    expect($parcel->refresh()->status)->toBe(ParcelStatus::Loaded);

    $fixture['departure']->update(['status' => DepartureStatus::Departed, 'departed_at' => now()]);
    expect($parcel->refresh()->status)->toBe(ParcelStatus::InTransit);
});

it('prints a manifest sorted by stop with public references and QR only', function (): void {
    $fixture = assignmentFixture();
    $first = assignmentParcel($fixture, 5000);
    payAndReady($this, $fixture, $first);
    approveCapacity($this, $fixture, $fixture['departure'], 10000);
    $this->actingAs($fixture['ops'], 'web')
        ->postJson('/parcels/data/'.$first->uuid.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertOk();

    $manifest = $this->actingAs($fixture['ops'], 'web')
        ->getJson('/parcels/data/departures/'.$fixture['departure']->uuid.'/manifest')
        ->assertOk()
        ->assertJsonPath('data.summary.parcels', 1)
        ->assertJsonPath('data.parcels.0.reference', $first->reference)
        ->assertJsonPath('data.parcels.0.qr_payload', route('api.v1.parcels.tracking', ['reference' => $first->reference]))
        ->json('data');

    expect($manifest['version'])->toBeString()
        ->and($manifest['stops'])->toHaveCount(2)
        ->and($manifest['parcels'][0])->not->toHaveKey('assignment_uuid')
        ->and($manifest['parcels'][0])->not->toHaveKey('parcel_uuid');

    $this->get('/parcels/manifest/'.$fixture['departure']->uuid.'/print')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('parcel-manifest')
            ->where('manifest.summary.parcels', 1)
            ->where('manifest.parcels.0.reference', $first->reference));
});

it('scopes the parcel manifest to the agency and refuses read-only directions', function (): void {
    $fixture = assignmentFixture();
    $parcel = assignmentParcel($fixture);
    payAndReady($this, $fixture, $parcel);
    approveCapacity($this, $fixture, $fixture['departure'], 5000);
    $this->actingAs($fixture['ops'], 'web')
        ->postJson('/parcels/data/'.$parcel->uuid.'/assign', ['departure_uuid' => $fixture['departure']->uuid])
        ->assertOk();

    $outsider = User::factory()->create([
        'agency_id' => Agency::factory()->create(['country' => 'BJ'])->id,
    ])->assignRole('agency_agent');
    $readOnly = User::factory()->create()->assignRole('general_management');

    $this->actingAs($fixture['agent'], 'web')
        ->getJson('/parcels/data/departures/'.$fixture['departure']->uuid.'/manifest')
        ->assertOk()
        ->assertJsonPath('data.summary.parcels', 1);
    $this->get('/parcels/manifest/'.$fixture['departure']->uuid.'/print')
        ->assertOk();

    $this->actingAs($outsider, 'web')
        ->getJson('/parcels/data/departures/'.$fixture['departure']->uuid.'/manifest')
        ->assertForbidden();
    $this->actingAs($readOnly, 'web')
        ->getJson('/parcels/data/departures/'.$fixture['departure']->uuid.'/manifest')
        ->assertForbidden();
});
