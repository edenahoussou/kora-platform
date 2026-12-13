<?php

use App\Models\User;
use App\Modules\Parcels\Actions\GenerateParcelLabelPdfAction;
use App\Modules\Parcels\Actions\GenerateParcelReceiptPdfAction;
use App\Modules\Parcels\Jobs\FiscalizeParcelInvoiceJob;
use App\Modules\Parcels\Models\ParcelAssignment;
use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Parcels\Services\ParcelReceipts;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Queue::fake([FiscalizeParcelInvoiceJob::class]);
});

/**
 * Contrat passager de /api/v1/parcels : jalons, sens d’envoi, suivi minimal et
 * téléchargement des PDF. Le scénario Colis vient de tests/Support/ParcelApiHelpers.php.
 */
it('requires authentication to download the parcel receipt', function (): void {
    $this->getJson('/api/v1/parcels/'.Str::uuid().'/receipt.pdf')->assertUnauthorized();
});

it('shows the intake timeline before the parcel has any public tracking call', function (): void {
    $route = apiParcelScenario();
    extract($route);
    Sanctum::actingAs($sender);
    $uuid = $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');

    $payload = $this->getJson('/api/v1/parcels/'.$uuid)->assertOk()->json('data');

    expect($payload['timeline'])->not->toBeEmpty()
        ->and($payload['timeline'][0])->toMatchArray(['kind' => 'preregistered', 'city' => 'Cotonou'])
        ->and($payload['timeline'][0])->toHaveKeys(['kind', 'observed_at', 'city'])
        ->and($payload['last_seen_city'])->toBe('Cotonou')
        ->and($payload['direction'])->toBe('outgoing');
});

it('orders the timeline and keeps internal events out of it', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    ParcelEvent::query()->create([
        'parcel_id' => $parcel->id,
        'hub_id' => $route['destination']->id,
        'kind' => 'arrived',
        'channel' => 'ops',
        'observed_at' => now()->addMinute(),
    ]);
    ParcelEvent::query()->create([
        'parcel_id' => $parcel->id,
        'kind' => 'print_requested',
        'channel' => 'ops',
        'observed_at' => now(),
    ]);

    Sanctum::actingAs($sender);
    $payload = $this->getJson('/api/v1/parcels/'.$parcel->uuid)->assertOk()->json('data');
    $kinds = array_column($payload['timeline'], 'kind');
    $observedAt = array_map(fn (array $step): int => strtotime((string) $step['observed_at']), $payload['timeline']);

    expect($kinds)->not->toContain('print_requested')
        ->and($kinds)->toContain('registered')
        ->and(end($kinds))->toBe('arrived')
        ->and(end($payload['timeline'])['city'])->toBe('Parakou')
        ->and($payload['last_seen_city'])->toBe('Parakou')
        ->and($observedAt)->toBe(collect($observedAt)->sort()->values()->all());
});

it('serves the parcel timeline and last seen city from the list', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    ParcelEvent::query()->create([
        'parcel_id' => $parcel->id,
        'hub_id' => $route['destination']->id,
        'kind' => 'arrived',
        'channel' => 'ops',
        'observed_at' => now()->addMinute(),
    ]);
    ParcelEvent::query()->create([
        'parcel_id' => $parcel->id,
        'kind' => 'print_requested',
        'channel' => 'ops',
        'observed_at' => now(),
    ]);

    Sanctum::actingAs($sender);
    $data = $this->getJson('/api/v1/parcels')->assertOk()->json('data');

    $kinds = array_column($data[0]['timeline'], 'kind');

    expect($data)->toHaveCount(1)
        ->and($data[0]['uuid'])->toBe($parcel->uuid)
        ->and($kinds)->not->toBeEmpty()
        ->and($kinds)->not->toContain('print_requested')
        ->and(end($kinds))->toBe('arrived')
        ->and($data[0]['last_seen_city'])->toBe('Parakou')
        ->and($data[0]['direction'])->toBe('outgoing');
});

it('returns the same public timeline on the list and on the detail', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    Sanctum::actingAs($sender);

    $listStep = $this->getJson('/api/v1/parcels')->assertOk()->json('data.0.timeline');
    $detailStep = $this->getJson('/api/v1/parcels/'.$parcel->uuid)->assertOk()->json('data.timeline');

    expect(array_column($listStep, 'kind'))->toBe(array_column($detailStep, 'kind'))
        ->and(array_column($listStep, 'observed_at'))->toBe(array_column($detailStep, 'observed_at'))
        ->and(array_column($listStep, 'city'))->toBe(array_column($detailStep, 'city'));
});

it('derives the direction from server-side access rules', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    Sanctum::actingAs($sender);
    $asSender = $this->getJson('/api/v1/parcels/'.$parcel->uuid)->assertOk()->json('data.direction');

    $recipient = apiVerifiedRecipient('+2290191000001');
    Sanctum::actingAs($recipient);
    $asRecipient = $this->getJson('/api/v1/parcels/'.$parcel->uuid)->assertOk()->json('data.direction');
    $listAsRecipient = $this->getJson('/api/v1/parcels')->assertOk()->json('data.0.direction');

    expect($asSender)->toBe('outgoing')
        ->and($asRecipient)->toBe('incoming')
        ->and($listAsRecipient)->toBe('incoming');
});

it('exposes the minimal live tracking fields without operations data', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    ParcelAssignment::query()->create([
        'parcel_id' => $parcel->id,
        'departure_id' => $departure->id,
        'bus_id' => $departure->bus_id,
        'return_leg' => false,
        'loaded_at' => now()->subHour(),
    ]);
    ParcelEvent::query()->create([
        'parcel_id' => $parcel->id,
        'hub_id' => $route['destination']->id,
        'kind' => 'arrived',
        'channel' => 'ops',
        'observed_at' => now()->addMinute(),
    ]);

    Sanctum::actingAs($sender);
    $payload = $this->getJson('/api/v1/parcels/'.$parcel->uuid)->assertOk()->json('data');

    expect($payload['line_name'])->toBe($departure->line->name)
        ->and($payload['last_seen_city'])->toBe('Parakou')
        ->and($payload['departure_uuid'])->toBe($departure->uuid)
        ->and($payload)->toHaveKey('tracking_updated_at')
        ->and($payload)->toHaveKey('eta')
        ->and($payload)->not->toHaveKey('registration_number')
        ->and($payload)->not->toHaveKey('seal_number')
        ->and($payload)->not->toHaveKey('latitude')
        ->and($payload)->not->toHaveKey('longitude');

    expect(json_encode($payload, JSON_THROW_ON_ERROR))
        ->not->toContain($departure->bus->registration_number);
});

it('returns the generated receipt PDF with mobile download headers', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    $content = '%PDF-1.4 KORA receipt';

    $this->mock(GenerateParcelReceiptPdfAction::class)
        ->shouldReceive('render')
        ->once()
        ->withArgs(fn (array $payload, string $reference): bool => $reference === $parcel->reference
            && isset($payload['receipt_status'], $payload['charge'], $payload['fiscal']))
        ->andReturn([
            'content' => $content,
            'filename' => 'recu-'.$parcel->reference.'.pdf',
        ]);

    Sanctum::actingAs($sender);
    $url = route('api.v1.parcels.receipt-pdf', ['parcel' => $parcel->uuid]);
    $response = $this->get($url);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="recu-'.$parcel->reference.'.pdf"')
        ->assertHeader('Content-Length', (string) strlen($content))
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe($content)
        ->and($url)->toContain($parcel->uuid)
        ->not->toContain('/'.$parcel->getKey().'/');
});

it('answers 422 when the receipt is not available yet', function (): void {
    $route = apiParcelScenario();
    extract($route);
    Sanctum::actingAs($sender);
    $uuid = $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');

    $this->mock(GenerateParcelReceiptPdfAction::class)->shouldReceive('render')->never();

    $this->getJson('/api/v1/parcels/'.$uuid.'/receipt.pdf')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'parcel_receipt_unavailable')
        ->assertJsonPath('error.message', 'Le reçu de ce colis n’est pas disponible : il n’a pas été réglé ou n’a pas de référence.');
});

it('forbids the receipt to a verified recipient', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    $recipient = apiVerifiedRecipient('+2290191000001');

    $this->mock(GenerateParcelReceiptPdfAction::class)->shouldReceive('render')->never();

    Sanctum::actingAs($recipient);
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/receipt.pdf')
        ->assertForbidden()
        ->assertJsonPath('message', 'Le reçu n’est disponible que pour l’expéditeur du colis.');
});

it('returns not found for a parcel outside the caller perimeter', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    $stranger = User::factory()->create()->assignRole('passenger');

    $this->mock(GenerateParcelReceiptPdfAction::class)->shouldReceive('render')->never();

    Sanctum::actingAs($stranger);
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/receipt.pdf')->assertNotFound();
});

it('returns the label PDF to the sender only', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    $this->mock(GenerateParcelLabelPdfAction::class)
        ->shouldReceive('render')
        ->once()
        ->andReturn(['content' => '%PDF-1.4 KORA label', 'filename' => 'bordereau-'.$parcel->reference.'.pdf']);

    Sanctum::actingAs($sender);
    $this->get(route('api.v1.parcels.label-pdf', ['parcel' => $parcel->uuid]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $recipient = apiVerifiedRecipient('+2290191000001');
    Sanctum::actingAs($recipient);
    $this->getJson(route('api.v1.parcels.label-pdf', ['parcel' => $parcel->uuid]))
        ->assertForbidden();
});

it('builds the receipt payload from the same service as the counter', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    $payload = app(ParcelReceipts::class)->build($parcel, 'receipt');

    expect($payload)->toHaveKeys(['receipt_status', 'receipt_label', 'reference', 'charge', 'fiscal'])
        ->and($payload['receipt_status'])->toBeIn(['certified', 'provisional']);
});
