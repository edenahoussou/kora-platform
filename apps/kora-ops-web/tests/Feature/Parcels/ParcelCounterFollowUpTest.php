<?php

use App\Models\User;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Monitoring\Services\SalesAnalytics;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelOutbox;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Parcels\Services\ParcelNotifications;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/**
 * @param  array<string, mixed>  $scenario
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function counterSalePayload(array $scenario, array $overrides = []): array
{
    return $overrides + [
        'security_declaration' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 10000,
    ] + apiParcelPayload($scenario);
}

/** @param array<string, mixed> $scenario */
function sellableDeparture(array $scenario, int $capacityGrams = 100000): Departure
{
    $departure = Departure::query()->where('status', DepartureStatus::Scheduled)->firstOrFail();
    ParcelSouteBudget::query()->updateOrCreate(['departure_id' => $departure->id], [
        'bus_id' => $departure->bus_id,
        'capacity_grams' => $capacityGrams,
        'authorized_weight_grams' => 18000000,
        'empty_weight_grams' => 12000000,
    ]);

    return $departure;
}

it('assigns the departure chosen by a counter agent without the reassignment permission', function (): void {
    $scenario = apiParcelScenario();
    $departure = sellableDeparture($scenario);
    expect($scenario['agent']->can('parcels.assign'))->toBeFalse();

    $response = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['itinerary_departure_uuids' => [$departure->uuid]]))
        ->assertCreated()
        ->assertJsonPath('data.parcel.status', 'assigned')
        ->assertJsonPath('data.assignment_warning', null);

    $parcel = Parcel::query()->where('uuid', $response->json('data.parcel.uuid'))->firstOrFail();
    expect($parcel->assignments()->whereNull('released_at')->value('departure_id'))->toBe($departure->id);

    // La réaffectation depuis le registre reste interdite à l'agent.
    $this->postJson("/parcels/data/{$parcel->uuid}/assign", ['departure_uuids' => [$departure->uuid]])->assertForbidden();
});

it('keeps the paid sale and warns the agent when the chosen departure has no room', function (): void {
    $scenario = apiParcelScenario();
    $departure = sellableDeparture($scenario, 1000);

    $response = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['itinerary_departure_uuids' => [$departure->uuid]]))
        ->assertCreated()
        ->assertJsonPath('data.parcel.status', 'ready')
        ->assertJsonPath('data.assignment_warning', __('parcels.hold_capacity_insufficient'));

    $parcel = Parcel::query()->where('uuid', $response->json('data.parcel.uuid'))->firstOrFail();
    expect($parcel->status)->toBe(ParcelStatus::Ready)
        ->and($parcel->assignments()->count())->toBe(0)
        ->and($parcel->events()->where('kind', 'assigned')->count())->toBe(0);
});

it('honours the notification choices and keeps the security declaration', function (bool $notify, array $kinds): void {
    $scenario = apiParcelScenario();
    $uuid = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, [
            'free_deposit' => true, 'sender_notify' => $notify, 'recipient_notify' => $notify,
        ]))->assertCreated()->json('data.parcel.uuid');
    $parcel = Parcel::query()->where('uuid', $uuid)->firstOrFail();

    app(ParcelNotifications::class)->milestone($parcel, 'arrived');

    expect(ParcelOutbox::query()->where('parcel_id', $parcel->id)->orderBy('id')->pluck('kind')->all())->toBe($kinds)
        ->and($parcel->registrationEvent()->first()->details)->toMatchArray([
            'security_declaration' => true, 'sender_notify' => $notify, 'recipient_notify' => $notify,
        ]);
})->with([
    'acceptées' => [true, ['registered', 'ready', 'arrived']],
    'refusées' => [false, []],
]);

it('shows a readable tracking page in a browser and the same JSON to applications', function (): void {
    $scenario = apiParcelScenario();
    $departure = sellableDeparture($scenario);
    $sale = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['itinerary_departure_uuids' => [$departure->uuid]]))
        ->assertCreated()->json('data');
    $url = $sale['documents']['tracking_url'];
    auth()->guard('web')->logout();

    $this->get($url, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee($sale['parcel']['reference'])
        ->assertSee('Prévu sur un car')
        ->assertDontSee('Expéditeur privé')
        ->assertDontSee('+2290191000000')
        ->assertDontSee('+2290191000001');

    foreach (['application/json', '*/*'] as $accept) {
        $this->get($url, ['Accept' => $accept])->assertOk()
            ->assertJsonPath('data.reference', $sale['parcel']['reference']);
    }

    $unknown = route('api.v1.parcels.tracking', ['reference' => 'KC-20200101-00000']);
    $this->get($unknown, ['Accept' => 'text/html'])->assertNotFound()->assertSee('Colis introuvable');
    $this->getJson($unknown)->assertNotFound()->assertExactJson(['message' => 'Ressource introuvable.']);
});

it('announces the arrival at the pickup point, not at the end of the line', function (): void {
    $scenario = apiParcelScenario();
    $departure = sellableDeparture($scenario);
    $sale = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['itinerary_departure_uuids' => [$departure->uuid]]))
        ->assertCreated()->json('data');
    $assignment = Parcel::query()->where('uuid', $sale['parcel']['uuid'])->firstOrFail()->assignments()->firstOrFail();
    $pickup = now()->addHours(5)->startOfSecond();
    $assignment->itineraryLeg->update(['planned_arrival_at' => $pickup]);
    $departure->update(['estimated_arrival_at' => $pickup->copy()->addHours(6), 'delay_minutes' => 20]);

    $eta = $this->getJson($sale['documents']['tracking_url'])->assertOk()->json('data.eta');
    expect($pickup->copy()->addMinutes(20)->equalTo($eta))->toBeTrue();
});

it('prints the receipt and the label in the display timezone', function (): void {
    $this->travelTo(now()->setTime(10, 25));
    $scenario = apiParcelScenario();
    $sale = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['free_deposit' => true]))
        ->assertCreated()->json('data');

    $this->get($sale['documents']['thermal_receipt_url'])->assertOk()->assertSee('11:25')->assertDontSee('10:25');
    $this->get($sale['documents']['label_url'])->assertOk()->assertSee('11:25')->assertDontSee('10:25');
});

it('explains why an account without agency sees no parcels and hides the counter', function (): void {
    apiParcelScenario();
    $manager = User::factory()->create(['agency_id' => null])->assignRole('agency_manager');

    $this->actingAs($manager, 'web')->getJson('/parcels/data')
        ->assertForbidden()->assertJsonPath('message', __('parcels.account_without_agency'));
    $this->get('/parcels')->assertOk()->assertInertia(fn ($page) => $page->where('canOpenCounter', false));
});

it('counts only the parcels the agency can receive', function (): void {
    $scenario = apiParcelScenario();
    $uuid = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['free_deposit' => true]))
        ->assertCreated()->json('data.parcel.uuid');
    Parcel::query()->where('uuid', $uuid)->firstOrFail()->update(['status' => ParcelStatus::Arrived]);
    $receiver = User::factory()->create(['agency_id' => $scenario['destination']->agency_id])->assignRole('agency_agent');

    $this->getJson('/parcels/data/indicators')->assertOk()->assertJsonPath('meta.awaiting_reception', 0);
    $this->actingAs($receiver, 'web')->getJson('/parcels/data/indicators')->assertOk()->assertJsonPath('meta.awaiting_reception', 1);
    $this->actingAs($scenario['ops'], 'web')->getJson('/parcels/data/indicators')->assertOk()->assertJsonPath('meta.awaiting_reception', 1);
});

it('answers a neutral 404 for a malformed or foreign parcel identifier', function (): void {
    $scenario = apiParcelScenario();
    $this->actingAs($scenario['sender']);
    $parcel = Parcel::query()->where('uuid', $this->postJson('/api/v1/parcels', apiParcelPayload($scenario))->assertCreated()->json('data.uuid'))->firstOrFail();
    $stranger = User::factory()->create()->assignRole('passenger');

    $this->actingAs($stranger);
    foreach (['pas-un-uuid', (string) Str::uuid(), $parcel->uuid] as $identifier) {
        $body = $this->getJson("/api/v1/parcels/{$identifier}")->assertNotFound()->getContent();
        expect($body)->not->toContain('App\\\\Modules')->not->toContain('No query results');
    }
});

it('refuses a name without any letter', function (): void {
    $scenario = apiParcelScenario();
    $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario, ['free_deposit' => true, 'sender_name' => '12345']))
        ->assertUnprocessable()->assertJsonValidationErrors('sender_name');
});

it('reconciles outbound sales without counting counter intake as a passenger preregistration', function (): void {
    $scenario = apiParcelScenario();
    $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', counterSalePayload($scenario))->assertCreated();
    $this->artisan('analytics:reconcile', ['day' => now()->toDateString()])
        ->expectsOutput('parcel_preregistered=0')->expectsOutput('parcel_weighed=1')
        ->expectsOutput('parcel_paid=1')->assertSuccessful();
});

it('records a counter sale once after commit without customer details or duplicate preregistration', function (): void {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging', 'analytics.project' => 'staging', 'analytics.region' => 'eu', 'analytics.key' => 'local-test']);
    $scenario = apiParcelScenario();
    $payload = counterSalePayload($scenario);
    $journey = fake()->uuid();
    $context = app(SalesAnalytics::class)->context($scenario['agent'], 'sale.parcels.guichet');
    $this->actingAs($scenario['agent'], 'web')->postJson('/sales-metrics', [
        'context' => $context, 'id' => fake()->uuid(), 'journey' => $journey, 'event' => 'payment_method_selected', 'method' => 'cash',
    ])->assertNoContent();
    $this->withHeader('X-Sales-Journey', $journey);
    $this->actingAs($scenario['agent'], 'web')->postJson('/parcels/data/direct-sale', $payload)->assertCreated();
    $rows = DB::table('sales_metrics')->get();
    expect($rows->pluck('event')->sort()->values()->all())->toBe(['parcel_paid', 'parcel_weighed', 'payment_attempted', 'payment_confirmed', 'payment_method_selected'])
        ->and($rows->where('event', '!=', 'payment_method_selected')->pluck('journey')->unique())->toHaveCount(1)
        ->and($rows->whereIn('event', ['payment_method_selected', 'payment_attempted'])->map(fn ($row) => json_decode($row->properties, true)['web_journey'])->unique())->toHaveCount(1)
        ->and($rows->toJson())->not->toContain($payload['sender_name'], $payload['recipient_phone']);
});

it('prevents a second parcel or payment when the counter retries a lost response', function (): void {
    $scenario = apiParcelScenario();
    $payload = counterSalePayload($scenario, ['free_deposit' => true]);
    $this->actingAs($scenario['agent'], 'web');
    $url = '/parcels/data/direct-sale';
    $sale = $this->postJson($url, $payload)->assertCreated()->json('data');
    $parcel = Parcel::whereUuid($sale['parcel']['uuid'])->sole();

    $this->postJson($url, $payload)->assertConflict();

    expect(Parcel::where('idempotency_key', $payload['idempotency_key'])->sole()->uuid)->toBe($parcel->uuid)
        ->and($parcel->payments()->sole()->uuid)->toBe($sale['payment']['uuid']);
});
