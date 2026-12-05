<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Services\ItinerarySearchService;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Actions\ResolveDepartureSellabilityAction;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OneOffDeparture;
use App\Modules\Departures\Services\DepartureSearchService;
use App\Modules\DynamicPricing\Actions\CalculateQuoteAction;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\PaymentManager;
use App\Modules\Payments\Providers\Fake\FakePaymentProvider;
use App\Modules\Settings\Settings\OperationsSettings;
use App\Modules\Ticketing\Jobs\IssueReservationTicketsJob;
use Carbon\CarbonImmutable;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 07:30:00', 'Africa/Porto-Novo'));
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->actor = User::factory()->create()->assignRole('operations_director');
    $this->origin = oneOffPoint('Cotonou', 'BJ');
    $this->mid = oneOffPoint('Lomé', 'TG');
    $this->destination = oneOffPoint('Accra', 'GH');
    $this->bus = oneOffBus('K-17');
    $this->payload = [
        'id' => (string) Str::uuid(), 'revision' => 0, 'state' => 'draft',
        'stop_uuids' => [$this->origin->uuid, $this->destination->uuid],
        'date' => '2026-12-07', 'time' => '09:00', 'timezone' => 'Africa/Porto-Novo',
    ];
    $settings = app(OperationsSettings::class);
    $settings->saleCutoffMinutes = 15;
    $settings->save();
});

function oneOffPoint(string $city, string $country): PhysicalStop
{
    return PhysicalStop::query()->create(['uuid' => (string) Str::uuid(), 'name' => 'Arrêt '.$city, 'city' => $city, 'country' => $country, 'status' => 'active']);
}

function oneOffBus(string $registration): Bus
{
    $bus = Bus::query()->create(['registration_number' => $registration, 'brand' => 'KORA', 'model' => 'Bus', 'seat_count' => 1, 'status' => 'active']);
    Seat::query()->create(['bus_id' => $bus->id, 'code' => '1A', 'type' => 'standard', 'sellable' => true, 'status' => 'active']);

    return $bus;
}

it('saves and resumes a draft without a bus and publishes at most once', function (): void {
    $route = route('programming.one-off.save');
    $this->actingAs($this->actor)->postJson($route, $this->payload)
        ->assertOk()->assertJsonPath('state', 'draft')->assertJsonPath('revision', 1)
        ->assertJsonPath('departureUuid', null);
    expect(Departure::query()->count())->toBe(0);
    $search = oneOffSaleSearch($this->origin, $this->destination, $this->payload['date']);
    $this->getJson($search)->assertOk()->assertJsonCount(0, 'data');

    $this->withoutVite();
    $this->get(route('programming.index', ['date' => '2026-12-07', 'view' => 'list']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('oneOffDepartures.0.id', $this->payload['id'])
            ->where('oneOffDepartures.0.state', 'draft')->where('oneOffDepartures.0.stop_uuids.0', $this->origin->uuid));

    $publish = array_replace($this->payload, ['revision' => 1, 'state' => 'published', 'duration' => 240, 'bus_uuid' => $this->bus->uuid]);
    $uuid = $this->postJson($route, $publish)->assertOk()->assertJsonPath('revision', 2)->json('departureUuid');
    $this->postJson($route, $publish)->assertOk()->assertJsonPath('departureUuid', $uuid)->assertJsonPath('revision', 2);
    $this->postJson($route, array_replace($publish, ['time' => '10:00']))->assertConflict();

    $departure = Departure::query()->where('uuid', $uuid)->firstOrFail();
    expect(OneOffDeparture::query()->count())->toBe(1)
        ->and($departure->tripStops()->pluck('physical_stop_id')->all())->toBe([$this->origin->id, $this->destination->id])
        ->and($departure->scheduledDepartureAt()->utc()->format('H:i'))->toBe('08:00')
        ->and(Line::query()->commercial()->count())->toBe(0)
        ->and(app(ResolveDepartureSellabilityAction::class)->handle($departure)->isSellable)->toBeFalse();
    $this->getJson($search)->assertOk()->assertJsonCount(0, 'data');
});

it('applies prices only to the published departure and supports adding a missing segment price', function (): void {
    $route = route('programming.one-off.save');
    $points = [$this->origin->uuid, $this->mid->uuid, $this->destination->uuid];
    $pricedSegment = ['origin' => $points[0], 'destination' => $points[2], 'amount' => 4750];
    $publish = array_replace($this->payload, [
        'state' => 'published', 'stop_uuids' => $points, 'duration' => 240,
        'bus_uuid' => $this->bus->uuid, 'prices' => [$pricedSegment],
    ]);

    $uuid = $this->actingAs($this->actor)->postJson($route, $publish)->assertOk()->json('departureUuid');
    $departure = Departure::query()->where('uuid', $uuid)->firstOrFail();
    [$origin, $mid, $destination] = $departure->tripStops()->all();
    $pricing = app(CalculateQuoteAction::class);
    expect($pricing->handle($departure, $origin, $destination)->final_amount)->toEqual(4750)
        ->and(Fare::query()->count())->toBe(0);
    expect(fn () => $pricing->handle($departure, $mid, $destination))->toThrow(ValidationException::class);

    $otherUuid = $this->postJson($route, array_replace($publish, [
        'id' => (string) Str::uuid(), 'bus_uuid' => oneOffBus('K-21')->uuid, 'prices' => [],
    ]))->assertOk()->json('departureUuid');
    $other = Departure::query()->where('uuid', $otherUuid)->firstOrFail();
    expect($departure->line_id)->toBe($other->line_id)
        ->and(app(ResolveDepartureSellabilityAction::class)->handle($other)->isSellable)->toBeFalse();

    $add = ['origin' => $points[1], 'destination' => $points[2], 'amount' => 2100];
    $this->postJson($route, array_replace($publish, ['revision' => 1, 'prices' => [$pricedSegment, $add]]))
        ->assertOk()->assertJsonPath('departureUuid', $uuid);
    expect($pricing->handle($departure, $mid, $destination)->final_amount)->toEqual(2100);
    $itineraries = app(ItinerarySearchService::class)->search($this->mid->uuid, $this->destination->uuid, CarbonImmutable::parse('2026-12-07'));
    expect($itineraries)->toHaveCount(1);
    $sellable = app(DepartureSearchService::class)->searchSellable([
        'from' => 'Lomé', 'to' => 'Accra', 'date' => '2026-12-07',
    ], sellableOnly: true);
    expect($sellable)->toHaveCount(1)->and($sellable->first()->departure->uuid)->toBe($uuid);
});

it('rechecks resource conflicts and rejects an omitted or reversed fare segment', function (): void {
    $route = route('programming.one-off.save');
    $publish = array_replace($this->payload, ['state' => 'published', 'duration' => 240, 'bus_uuid' => $this->bus->uuid]);
    $this->actingAs($this->actor)->postJson($route, $publish)->assertOk();
    $second = array_replace($publish, ['id' => (string) Str::uuid()]);
    $preview = $this->postJson(route('programming.one-off.preview'), $second)->assertOk();
    $preview->assertJsonPath('duplicateBus', 'K-17')->assertJsonPath('buses.0.seats', 1);
    expect($preview->json('buses.0.conflict'))->toContain('Déjà affecté');
    $this->postJson($route, $second)->assertUnprocessable()->assertJsonValidationErrors('bus_uuid');
    $this->postJson($route, array_replace($second, [
        'prices' => [['origin' => $this->origin->uuid, 'destination' => $this->mid->uuid, 'amount' => 2500]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('prices');
    expect(OneOffDeparture::query()->count())->toBe(1);
});

it('accepts publication after the sale cutoff and denies publication after departure', function (): void {
    $route = route('programming.one-off.save');
    $publish = array_replace($this->payload, [
        'state' => 'published', 'time' => '07:40', 'duration' => 240, 'bus_uuid' => $this->bus->uuid,
        'prices' => [['origin' => $this->origin->uuid, 'destination' => $this->destination->uuid, 'amount' => 2000]],
    ]);
    $uuid = $this->actingAs($this->actor)->postJson($route, $publish)->assertOk()->json('departureUuid');
    expect(app(ResolveDepartureSellabilityAction::class)->handle(Departure::query()->where('uuid', $uuid)->firstOrFail())->reason->value)->toBe('past_cutoff');
    $this->getJson(oneOffSaleSearch($this->origin, $this->destination, $this->payload['date']))
        ->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($route, array_replace($publish, ['id' => (string) Str::uuid(), 'time' => '07:29']))
        ->assertUnprocessable()->assertJsonValidationErrors('time');
    $this->actingAs(User::factory()->create())->postJson($route, $publish)->assertForbidden();
});

it('restores the countries of a one-off route already published before the correction', function (): void {
    $line = publishPricedOneOff($this)->line;
    $line->update(['countries_crossed' => null]);

    $migration = require database_path('migrations/2026_12_05_175217_backfill_one_off_line_countries.php');
    $migration->up();

    expect($line->refresh()->countries_crossed)->toBe(['BJ', 'GH']);
});

it('sells a seat on a published one-off through the passenger api and issues the ticket', function (): void {
    Http::preventStrayRequests();
    Queue::fake()->except([IssueReservationTicketsJob::class]);
    FakePaymentProvider::reset();
    $this->partialMock(PaymentManager::class)
        ->shouldReceive('resolve')->with('mtn_momo')->andReturn(new FakePaymentProvider);

    $departure = publishPricedOneOff($this);
    [$origin, $destination] = $departure->tripStops()->all();
    $seat = $this->bus->seats()->sole();
    $searchUrl = oneOffSaleSearch($this->origin, $this->destination, $this->payload['date']);
    $seatsUrl = "/api/v1/bus/departures/{$departure->uuid}/seats?".http_build_query([
        'origin_stop_uuid' => $origin->uuid, 'destination_stop_uuid' => $destination->uuid,
    ]);
    $this->getJson($searchUrl)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.total_amount', 4750)
        ->assertJsonPath('data.0.legs.0.departure_uuid', $departure->uuid)
        ->assertJsonPath('data.0.legs.0.line.is_international', true);
    $this->getJson($seatsUrl)->assertOk()->assertJsonPath('data.0.uuid', $seat->uuid)
        ->assertJsonPath('data.0.availability_status', 'available');

    Sanctum::actingAs(User::factory()->create());
    $quote = $this->postJson('/api/v1/bus/itinerary-quotes', [
        'passenger_count' => 1,
        'legs' => [[
            'leg_order' => 1, 'departure_uuid' => $departure->uuid,
            'origin_stop_uuid' => $origin->uuid, 'destination_stop_uuid' => $destination->uuid,
        ]],
    ])->assertOk()->assertJsonPath('data.pricing.total_amount', 4750);
    $hold = [
        'itinerary_quote_uuid' => $quote->json('data.itinerary_quote_uuid'),
        'idempotency_key' => (string) Str::uuid(),
        'passengers' => [['passenger_index' => 0, 'seat_assignments' => [['leg_order' => 1, 'seat_uuid' => $seat->uuid]]]],
    ];
    $reservation = $this->postJson('/api/v1/bus/itinerary-holds', $hold)
        ->assertCreated()->assertJsonPath('data.status', 'held')->json('data.uuid');
    $this->getJson($seatsUrl)->assertOk()->assertJsonPath('data.0.availability_status', 'held');
    $this->postJson('/api/v1/bus/itinerary-holds', array_replace($hold, ['idempotency_key' => (string) Str::uuid()]))
        ->assertConflict();

    $this->postJson("/api/v1/bookings/{$reservation}/passengers", [
        'passengers' => [['passenger_index' => 0] + oneOffPassenger()],
    ])->assertOk();
    $payment = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $reservation, 'method' => 'mobile_money', 'provider' => 'mtn_momo',
        'phone' => '+2290197421860', 'mobile_money_network' => 'mtn_momo', 'idempotency_key' => (string) Str::uuid(),
    ])->assertCreated()->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.amount', 4750)->json('data.uuid');
    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;
    $this->postJson("/api/v1/payments/{$payment}/verify")
        ->assertOk()->assertJsonPath('data.status', 'confirmed');
    FakePaymentProvider::reset();

    $this->getJson("/api/v1/bookings/{$reservation}/tickets")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'issued')
        ->assertJsonPath('data.0.qr_code', fn (string $qr): bool => substr_count($qr, '.') === 1)
        ->assertJsonPath('data.0.segments.0.departure_uuid', $departure->uuid)
        ->assertJsonPath('data.0.segments.0.seat_uuid', $seat->uuid);
    $this->getJson($seatsUrl)->assertOk()->assertJsonPath('data.0.availability_status', 'occupied');
    $this->getJson($searchUrl)->assertOk()->assertJsonCount(0, 'data');
});

it('sells a seat on a published one-off through the counter and issues the ticket', function (): void {
    Http::preventStrayRequests();
    Queue::fake()->except([IssueReservationTicketsJob::class]);
    $this->withoutVite();
    $departure = publishPricedOneOff($this);
    [$origin, $destination] = $departure->tripStops()->all();
    $seat = $this->bus->seats()->sole();
    $agency = Agency::query()->create(['code' => 'DP-VENTE', 'name' => 'Agence test', 'city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active']);
    $agent = User::factory()->create(['agency_id' => $agency->id])->assignRole('agency_agent');
    $cash = CashSession::query()->create([
        'agent_id' => $agent->id, 'agency_id' => $agency->id, 'business_date' => $this->payload['date'],
        'opening_float' => 0, 'expected_balance' => 0, 'status' => 'open', 'opened_at' => now(),
    ]);
    CashLedger::query()->create([
        'cash_session_id' => $cash->id, 'ledger_key' => 'cash', 'kind' => 'cash',
        'opening_balance' => 0, 'expected_balance' => 0, 'status' => 'open', 'opened_by' => $agent->id, 'opened_at' => now(),
    ]);

    $context = ['date' => $this->payload['date'], 'from' => 'Cotonou', 'to' => 'Accra', 'trip_type' => 'one_way'];
    $legs = ['outbound_legs' => [['departure_uuid' => $departure->uuid, 'origin_stop_uuid' => $origin->uuid, 'destination_stop_uuid' => $destination->uuid]]];
    $this->actingAs($agent)->get(route('sale', $context))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('outboundItineraries.0.legs.0.departureUuid', $departure->uuid)
            ->where('outboundItineraries.0.legs.0.line.isInternational', true));
    $this->post(route('sale.seats'), $context + $legs)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('itineraryLegSeats.0.seats.0.uuid', $seat->uuid)
            ->where('itineraryLegSeats.0.seats.0.availabilityStatus', 'available'));

    $this->post(route('sale.confirm'), $context + $legs + [
        'passenger_count' => 1, 'idempotency_key' => (string) Str::uuid(),
        'passengers' => [['passenger_index' => 0, 'seat_assignments' => [['leg_order' => 1, 'direction' => 'outbound', 'seat_uuid' => $seat->uuid]]]],
    ])->assertRedirect()->assertSessionHasNoErrors();
    $reservation = Reservation::query()->sole();
    expect($reservation->status)->toBe(ReservationStatus::Held)->and($reservation->total_amount)->toBe(4750);
    $this->post(route('sale.passengers', $reservation), $context + [
        'information_confirmed' => true, 'passengers' => [oneOffPassenger() + ['seat_uuid' => $seat->uuid]],
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->post(route('sale.payment', $reservation), [
        'method' => 'cash', 'amount' => 4750, 'cash_received_amount' => 5000, 'payer_name' => 'Voyageur Test',
        'idempotency_key' => (string) Str::uuid(), 'verified_manually' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($reservation->refresh()->status)->toBe(ReservationStatus::Ticketed)
        ->and($reservation->tickets()->count())->toBe(1)
        ->and($reservation->segments()->sole()->seat_id)->toBe($seat->id);
    $this->assertDatabaseHas('payments', ['reservation_id' => $reservation->id, 'method' => 'cash', 'amount' => 4750, 'change_amount' => 250]);
    $this->assertDatabaseHas('cash_movements', ['type' => 'counter_sale_cash', 'created_by' => $agent->id, 'amount' => 4750]);
});

function publishPricedOneOff(object $test): Departure
{
    $uuid = $test->actingAs($test->actor)->postJson(route('programming.one-off.save'), array_replace($test->payload, [
        'state' => 'published', 'duration' => 240, 'bus_uuid' => $test->bus->uuid,
        'prices' => [['origin' => $test->origin->uuid, 'destination' => $test->destination->uuid, 'amount' => 4750]],
    ]))->assertOk()->json('departureUuid');

    return Departure::query()->where('uuid', $uuid)->firstOrFail();
}

function oneOffSaleSearch(PhysicalStop $origin, PhysicalStop $destination, string $date): string
{
    return '/api/v1/bus/itineraries?'.http_build_query([
        'from_physical_stop_uuid' => $origin->uuid, 'to_physical_stop_uuid' => $destination->uuid,
        'date' => $date, 'passenger_count' => 1,
    ]);
}

/** @return array<string, string> */
function oneOffPassenger(): array
{
    return [
        'first_name' => 'Aïcha', 'last_name' => 'Test', 'phone' => '+2290197421860', 'nationality' => 'BJ',
        'document_type' => 'passport', 'document_number' => 'KORA-TEST-01', 'birth_date' => '1994-04-18',
    ];
}
