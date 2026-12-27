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
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Services\ParcelIntake;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Contrat de l'app convoyeur : manifeste de soute, scan en ligne et scan
 * différé, toujours à travers une vraie session de terminal P501.
 */
beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Queue::fake([FiscalizeParcelInvoiceJob::class]);
    $this->travelTo(now()->setTime(9, 0));
});

/** @return array<string, mixed> */
function conductorScanFixture(): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create(['agency_id' => $originAgency->id, 'stop_id' => $originStop->id, 'enabled' => true]);
    $destination = ParcelHub::query()->create(['agency_id' => $destinationAgency->id, 'stop_id' => $destinationStop->id, 'enabled' => true]);
    $ops = User::factory()->create()->assignRole('operations_director');
    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');
    $conductor = User::factory()->create()->assignRole('conductor');
    activeParcelTariffForTest();
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);
    $bus = Bus::query()->create([
        'registration_number' => 'SCAN-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active',
    ]);
    $departure = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id, 'conductor_id' => $conductor->id,
        'departure_date' => now()->toDateString(), 'departure_time' => '12:00', 'status' => DepartureStatus::Boarding,
        'stop_times' => [
            ['stop_uuid' => $originStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $destinationStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    $session = CashSession::factory()->create(['agent_id' => $agent->id, 'agency_id' => $originAgency->id]);
    CashLedger::factory()->create(['cash_session_id' => $session->id]);
    $terminal = TerminalP501::factory()->active()->create(['assigned_user_id' => $conductor->id]);
    $token = $conductor->createToken('device:field', ['*'], now()->addDay())->plainTextToken;

    return compact('line', 'originStop', 'destinationStop', 'origin', 'destination', 'ops', 'agent', 'conductor', 'bus', 'departure', 'terminal', 'token');
}

/** @param array<string, mixed> $fixture */
function conductorReadyParcel(array $fixture): Parcel
{
    $parcel = app(ParcelIntake::class)->createForDeposit($fixture['origin'], $fixture['destination'], $fixture['agent'], [
        'idempotency_key' => (string) Str::uuid(),
        'sender_name' => 'Expéditeur Scan', 'sender_phone' => '+2290191000300',
        'recipient_name' => 'Destinataire Scan', 'recipient_phone' => '+2290191000301',
        'contents' => 'Carton', 'weight_grams' => 3000,
    ], true);
    $web = '/parcels/data/'.$parcel->uuid;
    test()->actingAs($fixture['agent'], 'web')->postJson($web.'/inspect', ['weight_grams' => 3000, 'category' => 'allowed'])->assertOk();
    test()->postJson($web.'/pay', [
        'method' => 'cash', 'amount' => 1500, 'cash_received_amount' => 1500, 'idempotency_key' => (string) Str::uuid(),
    ])->assertSuccessful();
    test()->postJson($web.'/ready')->assertOk();

    return $parcel->refresh();
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  list<Departure>  $departures
 */
function conductorAssign(array $fixture, Parcel $parcel, array $departures): void
{
    test()->actingAs($fixture['ops'], 'web');
    foreach ($departures as $departure) {
        test()->putJson('/parcels/data/departures/'.$departure->uuid.'/capacity', [
            'authorized_weight_grams' => 8_000_000, 'empty_weight_grams' => 6_000_000, 'capacity_grams' => 50_000,
        ])->assertOk();
    }
    test()->postJson('/parcels/data/'.$parcel->uuid.'/assign', [
        'departure_uuids' => array_map(fn (Departure $departure): string => $departure->uuid, $departures),
    ])->assertOk();
}

/** @param array<string, mixed> $fixture */
function conductorOpenSession(array $fixture): void
{
    Auth::forgetGuards();
    test()->withHeaders([
        'Authorization' => 'Bearer '.$fixture['token'],
        'X-Terminal-Serial' => $fixture['terminal']->serial_number,
    ])->postJson('/api/v1/ops-mobile/terminal/handshake', [
        'serial_number' => $fixture['terminal']->serial_number,
        'hardware_model' => 'P501', 'os_version' => 'Android 13', 'app_version' => '2.4.1',
    ])->assertOk();
}

/** @return array<string, string> */
function conductorScanBody(Parcel $parcel, Stop $stop, string $direction, ?string $observedAt = null): array
{
    return [
        'reference' => (string) $parcel->reference,
        'stop_uuid' => $stop->uuid,
        'direction' => $direction,
        'operation_uuid' => (string) Str::uuid(),
        'observed_at' => $observedAt ?? now()->toIso8601String(),
    ];
}

/** @param array<string, string> $body */
function conductorScan(Departure $departure, array $body): TestResponse
{
    return test()->postJson('/api/v1/ops/parcels/departures/'.$departure->uuid.'/scan', $body);
}

it('replays a scan sent with sub-second precision without a conflict', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    conductorOpenSession($fixture);
    $this->travel(5)->minutes();

    // Format de DateTime.now().toUtc().toIso8601String() en Dart.
    $body = conductorScanBody($parcel, $fixture['originStop'], 'load', now()->subSecond()->format('Y-m-d\TH:i:s').'.123456Z');

    conductorScan($fixture['departure'], $body)->assertOk()->assertJsonPath('data.status', 'loaded');
    conductorScan($fixture['departure'], $body)->assertOk()->assertJsonPath('data.status', 'loaded');
    expect($parcel->events()->where('kind', 'loaded')->count())->toBe(1);

    conductorScan($fixture['departure'], [...$body, 'direction' => 'unload'])
        ->assertConflict()->assertJsonPath('error.code', 'operation_uuid_reused');
});

it('stores the real instant of a scan observed with a local offset', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    conductorOpenSession($fixture);
    $this->travel(5)->minutes();

    $observedAt = now()->startOfSecond();
    $body = conductorScanBody($parcel, $fixture['originStop'], 'load', $observedAt->copy()->setTimezone('Africa/Porto-Novo')->toIso8601String());

    conductorScan($fixture['departure'], $body)->assertOk();
    conductorScan($fixture['departure'], $body)->assertOk();
    expect($parcel->assignments()->sole()->loaded_at->equalTo($observedAt))->toBeTrue();
});

it('gives the conductor the stops and progress of its own leg', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    $transfer = PhysicalStop::query()->create([
        'uuid' => (string) Str::uuid(), 'name' => 'Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'status' => 'active',
    ]);
    $fixture['destinationStop']->update(['stop_order' => 3]);
    $firstTransferStop = Stop::query()->create([
        'uuid' => (string) Str::uuid(), 'line_id' => $fixture['line']->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon 1', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 100, 'status' => 'active',
    ]);
    $fixture['departure']->update(['stop_times' => [
        ['stop_uuid' => $fixture['originStop']->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
        ['stop_uuid' => $firstTransferStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 120],
    ]]);
    $line = Line::query()->create([
        'uuid' => (string) Str::uuid(), 'code' => 'L'.Str::random(6), 'name' => 'Bohicon - Parakou', 'type' => 'nationale', 'status' => 'active',
    ]);
    $secondTransferStop = Stop::query()->create([
        'uuid' => (string) Str::uuid(), 'line_id' => $line->id, 'physical_stop_id' => $transfer->id,
        'name' => 'Bohicon 2', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'status' => 'active',
    ]);
    $finalStop = Stop::query()->create([
        'uuid' => (string) Str::uuid(), 'line_id' => $line->id, 'physical_stop_id' => $fixture['destinationStop']->physical_stop_id,
        'name' => 'Parakou 2', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 320, 'status' => 'active',
    ]);
    $secondLeg = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $fixture['bus']->id, 'conductor_id' => $fixture['conductor']->id,
        'departure_date' => now()->toDateString(), 'departure_time' => '17:00', 'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $secondTransferStop->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null],
            ['stop_uuid' => $finalStop->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240],
        ],
    ]);
    conductorAssign($fixture, $parcel, [$fixture['departure'], $secondLeg]);
    conductorOpenSession($fixture);

    $manifest = fn (Departure $departure) => $this->getJson('/api/v1/ops/parcels/departures/'.$departure->uuid.'/manifest')->assertOk();

    $manifest($fixture['departure'])
        ->assertJsonPath('data.parcels.0.load_stop_uuid', $fixture['originStop']->uuid)
        ->assertJsonPath('data.parcels.0.unload_stop_uuid', $firstTransferStop->uuid)
        ->assertJsonPath('data.parcels.0.destination_stop', $fixture['destinationStop']->name)
        ->assertJsonPath('data.parcels.0.unloaded_at', null)
        ->assertJsonPath('data.summary.unloaded', 0);
    $manifest($secondLeg)
        ->assertJsonPath('data.parcels.0.load_stop_uuid', $secondTransferStop->uuid)
        ->assertJsonPath('data.parcels.0.unload_stop_uuid', $finalStop->uuid);

    conductorScan($secondLeg, conductorScanBody($parcel, $secondTransferStop, 'load'))
        ->assertConflict()->assertJsonPath('error.code', 'previous_leg_not_unloaded');
    conductorScan($fixture['departure'], conductorScanBody($parcel, $fixture['originStop'], 'load'))->assertOk();
    $this->travel(10)->minutes();
    $fixture['departure']->update(['status' => DepartureStatus::Departed, 'departed_at' => now()]);
    $this->travel(2)->hours();
    conductorScan($fixture['departure'], conductorScanBody($parcel, $firstTransferStop, 'unload'))
        ->assertOk()->assertJsonPath('data.status', 'in_transit');
    $manifest($fixture['departure'])
        ->assertJsonPath('data.parcels.0.unloaded_at', now()->startOfSecond()->toIso8601String())
        ->assertJsonPath('data.summary.unloaded', 1);
    conductorScan($secondLeg, conductorScanBody($parcel, $secondTransferStop, 'load'))->assertOk();
});

it('returns a stable code for every refused scan', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorOpenSession($fixture);
    $scan = fn (Stop $stop, string $direction, ?string $observedAt = null) => conductorScan(
        $fixture['departure'], conductorScanBody($parcel, $stop, $direction, $observedAt),
    );

    $scan($fixture['originStop'], 'load')->assertConflict()
        ->assertJsonPath('error.code', 'parcel_not_assigned')
        ->assertJsonStructure(['message', 'error' => ['code', 'message']]);

    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    conductorOpenSession($fixture);

    $scan($fixture['destinationStop'], 'load')->assertConflict()->assertJsonPath('error.code', 'wrong_stop');
    $scan($fixture['originStop'], 'load', now()->addMinutes(10)->toIso8601String())
        ->assertConflict()->assertJsonPath('error.code', 'scan_outside_window');
    $scan($fixture['destinationStop'], 'unload')->assertConflict()->assertJsonPath('error.code', 'parcel_not_loaded');

    $incident = $parcel->incidents()->create([
        'kind' => 'damage', 'description' => 'Carton ouvert.', 'blocking' => true, 'idempotency_key' => (string) Str::uuid(),
    ]);
    $scan($fixture['originStop'], 'load')->assertConflict()->assertJsonPath('error.code', 'parcel_blocked');
    $incident->update(['resolved_at' => now()]);

    $scan($fixture['originStop'], 'load')->assertOk();
    $scan($fixture['originStop'], 'load')->assertConflict()->assertJsonPath('error.code', 'parcel_already_loaded');
    $scan($fixture['destinationStop'], 'unload')->assertConflict()->assertJsonPath('error.code', 'departure_not_departed');

    $this->travel(1)->minutes();
    $fixture['departure']->update(['status' => DepartureStatus::Departed, 'departed_at' => now()]);
    $scan($fixture['destinationStop'], 'unload', now()->subSeconds(30)->toIso8601String())
        ->assertConflict()->assertJsonPath('error.code', 'unload_before_departure');
    $scan($fixture['destinationStop'], 'unload')->assertOk()->assertJsonPath('data.status', 'arrived');
    $scan($fixture['destinationStop'], 'unload')->assertConflict()->assertJsonPath('error.code', 'parcel_already_unloaded');
    expect($parcel->refresh()->status)->toBe(ParcelStatus::Arrived);
});

it('refuses loading observed after the bus left', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    conductorOpenSession($fixture);
    $this->travel(1)->minutes();
    $fixture['departure']->update(['status' => DepartureStatus::Departed, 'departed_at' => now()]);
    $this->travel(1)->minutes();

    conductorScan($fixture['departure'], conductorScanBody($parcel, $fixture['originStop'], 'load'))
        ->assertConflict()->assertJsonPath('error.code', 'departure_already_departed');
});

it('keeps scans behind the crew, the permission and the terminal session', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    $url = '/api/v1/ops/parcels/departures/'.$fixture['departure']->uuid;

    Auth::forgetGuards();
    $this->postJson($url.'/scan', conductorScanBody($parcel, $fixture['originStop'], 'load'))->assertUnauthorized();

    conductorOpenSession($fixture);
    $this->withHeader('X-Terminal-Serial', 'P501-INCONNU')->getJson($url.'/manifest')
        ->assertNotFound()->assertJsonPath('error.code', 'terminal_unknown');
    $this->withHeader('X-Terminal-Serial', $fixture['terminal']->serial_number);

    conductorScan($fixture['departure'], [...conductorScanBody($parcel, $fixture['originStop'], 'load'), 'reference' => 'KC-20200101-00000'])
        ->assertNotFound();
    conductorScan($fixture['departure'], [
        ...conductorScanBody($parcel, $fixture['originStop'], 'load'), 'reference' => route('api.v1.parcels.tracking', ['reference' => $parcel->reference]),
    ])->assertUnprocessable()->assertJsonValidationErrors('reference');

    $manifest = $this->getJson($url.'/manifest')->assertOk();
    expect($manifest->getContent())
        ->not->toContain('+2290191000300')->not->toContain('+2290191000301')
        ->not->toContain('Expéditeur Scan')->not->toContain('Destinataire Scan');

    $fixture['departure']->update(['conductor_id' => User::factory()->create()->assignRole('conductor')->id]);
    $this->getJson($url.'/manifest')->assertForbidden();
    conductorScan($fixture['departure'], conductorScanBody($parcel, $fixture['originStop'], 'load'))->assertForbidden();
    expect($parcel->refresh()->status)->toBe(ParcelStatus::Assigned);
});

it('limits scans per conductor', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorOpenSession($fixture);
    foreach (range(1, 60) as $attempt) {
        conductorScan($fixture['departure'], conductorScanBody($parcel, $fixture['originStop'], 'load'))->assertConflict();
    }

    conductorScan($fixture['departure'], conductorScanBody($parcel, $fixture['originStop'], 'load'))->assertTooManyRequests();
});

it('synchronises an offline scan and explains each refusal', function (): void {
    $fixture = conductorScanFixture();
    $parcel = conductorReadyParcel($fixture);
    conductorAssign($fixture, $parcel, [$fixture['departure']]);
    conductorOpenSession($fixture);
    $this->travel(5)->minutes();
    $observedAt = now()->subMinute()->format('Y-m-d\TH:i:s').'.654321Z';
    $online = conductorScanBody($parcel, $fixture['originStop'], 'load', $observedAt);
    $payload = ['departure_uuid' => $fixture['departure']->uuid, 'reference' => $parcel->reference, 'stop_uuid' => $fixture['originStop']->uuid];
    $submit = fn (string $operationUuid, array $payload) => $this->postJson('/api/v1/ops/sync/batches', [
        'batch_uuid' => (string) Str::uuid(),
        'operations' => [[
            'operation_uuid' => $operationUuid, 'operation_type' => 'parcel.load',
            'local_recorded_at' => $observedAt, 'payload' => $payload,
        ]],
    ])->assertOk();

    // Réponse en ligne perdue, puis reprise par le lot avec la même opération.
    conductorScan($fixture['departure'], $online)->assertOk();
    $submit($online['operation_uuid'], $payload)
        ->assertJsonPath('data.operations.0.status', 'accepted')
        ->assertJsonPath('data.operations.0.result.code', 'parcel_scan_accepted');

    $submit((string) Str::uuid(), $payload)
        ->assertJsonPath('data.operations.0.status', 'conflict')
        ->assertJsonPath('data.operations.0.result.code', 'parcel_scan_conflict')
        ->assertJsonPath('data.operations.0.result.reasonCode', 'parcel_already_loaded');
    $submit((string) Str::uuid(), [...$payload, 'stop_uuid' => 'pas-un-uuid'])
        ->assertJsonPath('data.operations.0.status', 'rejected')
        ->assertJsonPath('data.operations.0.result.code', 'invalid_parcel_scan');
    expect($parcel->events()->where('kind', 'loaded')->count())->toBe(1);
});
