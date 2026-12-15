<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Models\Reservation;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    // La vente convoyeur est derrière un feature flag (MEZ-197) : ces tests
    // la couvrent, ils l'activent explicitement.
    app(OperationsSettings::class)->onboardSalesEnabled = true;
});

function saleUser(string $role): User
{
    $user = User::factory()->create(['agency_id' => Agency::factory()->create()->id]);
    $user->assignRole($role);

    return $user;
}

/** @return array<string, string> */
function saleHeaders(User $user): array
{
    // Même raison que progHeaders() : le garde mémorise l'utilisateur de
    // la requête précédente ; chaque jeu d'en-têtes repart d'un garde vierge.
    Auth::forgetGuards();

    return [
        'Authorization' => 'Bearer '.$user->createToken('device:field', ['*'], now()->addDay())->plainTextToken,
        'X-Terminal-Serial' => 'P501-SALE-01',
    ];
}

function saleStop(Line $line, string $name, string $city, int $order, float $km): Stop
{
    $physical = PhysicalStop::query()->create([
        'uuid' => (string) Str::uuid(), 'name' => $name, 'city' => $city, 'country' => 'BJ', 'status' => 'active',
    ]);

    return Stop::query()->create([
        'line_id' => $line->id, 'physical_stop_id' => $physical->id,
        'name' => $name, 'city' => $city, 'country' => 'BJ',
        'stop_order' => $order, 'km_from_origin' => $km, 'status' => 'active',
    ]);
}

function saleFare(Line $line, Stop $origin, Stop $destination, int $amount): Fare
{
    return Fare::query()->create([
        'line_id' => $line->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => $amount,
        'currency' => 'XOF',
        'effective_from' => '2026-01-01',
        'status' => 'active',
    ]);
}

/**
 * Ligne Cotonou → Abomey → Parakou (3 arrêts), bus 2 sièges, tarifs sur
 * les trois couples, départ affecté au convoyeur donné.
 *
 * @return array{line: Line, stops: array{0: Stop, 1: Stop, 2: Stop}, bus: Bus, seats: array{0: Seat, 1: Seat}, departure: Departure}
 */
function saleWorld(User $conductor, string $status = 'departed'): array
{
    TerminalP501::query()->firstOrCreate(['serial_number' => 'P501-SALE-01']);

    $line = Line::query()->create([
        'code' => 'SALE-'.Str::upper(Str::random(4)),
        'name' => 'Cotonou - Parakou',
        'type' => 'nationale',
        'countries_crossed' => ['BJ'],
        'distance_km' => 420,
        'estimated_duration_minutes' => 360,
        'status' => 'active',
    ]);

    $stops = [
        saleStop($line, 'Cotonou Gare', 'Cotonou', 1, 0),
        saleStop($line, 'Abomey Gare', 'Abomey', 2, 145),
        saleStop($line, 'Parakou Gare', 'Parakou', 3, 420),
    ];

    saleFare($line, $stops[0], $stops[1], 1500);
    saleFare($line, $stops[1], $stops[2], 3500);
    saleFare($line, $stops[0], $stops[2], 4500);

    $bus = Bus::query()->create([
        'registration_number' => 'SALE-BUS-'.Str::random(4), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 2, 'status' => 'active',
    ]);
    $seats = [
        Seat::query()->create(['bus_id' => $bus->id, 'code' => '1A', 'type' => 'standard', 'sellable' => true, 'status' => 'active']),
        Seat::query()->create(['bus_id' => $bus->id, 'code' => '1B', 'type' => 'standard', 'sellable' => true, 'status' => 'active']),
    ];

    $departure = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id,
        'departure_date' => now()->toDateString(), 'departure_time' => '08:00',
        'estimated_arrival_at' => now()->addHours(6), 'status' => $status,
        'conductor_id' => $conductor->id,
        // Horaires publiés par arrêt : sans eux, le moteur de devis refuse
        // les segments touchant un arrêt intermédiaire (horaires incomplets).
        'stop_times' => [
            ['stop_uuid' => $stops[0]->uuid, 'arrival_minutes' => 0, 'departure_minutes' => 0],
            ['stop_uuid' => $stops[1]->uuid, 'arrival_minutes' => 150, 'departure_minutes' => 160],
            ['stop_uuid' => $stops[2]->uuid, 'arrival_minutes' => 360, 'departure_minutes' => 360],
        ],
    ]);

    return ['line' => $line, 'stops' => $stops, 'bus' => $bus, 'seats' => $seats, 'departure' => $departure];
}

/** Prix d'un aller simple pour `passenger_count` voyageurs puis hold du siège. */
function saleQuote(Departure $departure, User $conductor, Stop $origin, Stop $destination, int $passengerCount = 1): string
{
    $response = test()->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/quote",
        [
            'origin_stop_uuid' => $origin->uuid,
            'destination_stop_uuid' => $destination->uuid,
            'passenger_count' => $passengerCount,
        ],
    )->assertCreated();

    return (string) $response->json('data.itinerary_quote_uuid');
}

it('serves the sale context of the assigned departure to the conductor', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor, 'departed');
    $departure = $world['departure'];

    $response = $this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sale/context")
        ->assertOk();

    expect($response->json('data.departure.uuid'))->toBe($departure->uuid)
        ->and($response->json('data.departure.status'))->toBe('departed')
        ->and($response->json('data.departure.line.code'))->toBe($world['line']->code)
        ->and(collect($response->json('data.stops'))->pluck('city')->all())->toBe(['Cotonou', 'Abomey', 'Parakou'])
        ->and($response->json('data.seat_summary'))->toBe(['sellable' => 2, 'occupied_or_held' => 0, 'available' => 2]);
});

it('opens the sale to a conductor who is not assigned, and to the agency roles', function (string $role): void {
    // Retour lead : le convoyeur vend sur tous les départs, comme un agent
    // d'agence au comptoir — aucune affectation préalable n'est exigée.
    $assigned = saleUser('conductor');
    app(OperationsSettings::class)->terminalCounterEnabled = true;
    $world = saleWorld($assigned, 'scheduled');
    $world['departure']->update(['departure_date' => now()->addDay()->toDateString()]);

    $seller = saleUser($role);
    expect($seller->id)->not->toBe($assigned->id);

    $this->withHeaders(saleHeaders($seller))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/context")
        ->assertOk()
        ->assertJsonPath('data.departure.uuid', $world['departure']->uuid);
})->with(['conductor', 'agency_agent', 'agency_manager']);

it('refuses the sale to a field role without the onboard sale permission', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);

    $driver = saleUser('bus_driver');
    $world['departure']->update(['driver_id' => $driver->id]);

    $this->withHeaders(saleHeaders($driver))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/context")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'sale_not_authorized');
});

it('refuses the sale once the online window is closed, on arrival and on cancellation', function (string $status, int $httpStatus): void {
    $conductor = saleUser('conductor');
    // Départ du jour à 08:00 : sa fenêtre de vente en ligne est refermée
    // (cutoff dépassé), et `arrived` / `cancelled` ne sont vendables nulle
    // part. Le terrain n'ajoute que `boarding` et `departed`.
    $world = saleWorld($conductor, $status);

    $this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/segments")
        ->assertStatus($httpStatus)
        ->assertJsonPath('error.code', 'departure_not_sellable');
})->with([
    'scheduled past cutoff' => ['scheduled', 422],
    'arrived' => ['arrived', 422],
    // Le départ annulé reste visible ici (pas de filtrage équipage) mais
    // n'est plus vendable : 422, et non un 403 trompeur.
    'cancelled' => ['cancelled', 422],
]);

it('accepts the sale on a scheduled departure whose online window is still open', function (): void {
    // Mêmes règles que le guichet : un départ encore vendable en ligne l'est
    // aussi depuis le terminal.
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor, 'scheduled');
    $world['departure']->update([
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
    ]);

    $this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/segments")
        ->assertOk();
});

it('accepts the sale while boarding and once departed', function (string $status): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor, $status);

    $this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/segments")
        ->assertOk();
})->with(['boarding', 'departed']);

it('lists the sellable segments with fare and availability', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, $abo, $par] = $world['stops'];

    $response = $this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/segments")
        ->assertOk();

    $segments = collect($response->json('data'));

    expect($segments)->toHaveCount(3)
        ->and($segments->firstWhere('origin_stop.city', 'Cotonou')['destination_stop']['city'])->toBe('Abomey')
        ->and($segments->firstWhere('destination_stop.city', 'Parakou'))->not->toBeNull();

    $long = $segments->first(
        fn (array $s): bool => $s['origin_stop']['city'] === 'Cotonou' && $s['destination_stop']['city'] === 'Parakou',
    );
    expect($long['base_amount'])->toBe(4500)
        ->and($long['currency'])->toBe('XOF')
        ->and($long['available_seats'])->toBe(2);

    // Le sens inverse n'est jamais proposé.
    expect($segments->firstWhere('origin_stop.city', 'Parakou'))->toBeNull();
});

it('drops the availability once a seat is held on an overlapping segment', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, $abo, $par] = $world['stops'];
    $departure = $world['departure'];

    $quoteUuid = saleQuote($departure, $conductor, $abo, $par);
    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quoteUuid,
            'idempotency_key' => 'hold-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000001', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertCreated();

    $segments = collect($this->withHeaders(saleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sale/segments")
        ->assertOk()->json('data'));

    // Abomey → Parakou perd une place ; Cotonou → Parakou aussi
    // (chevauchement) ; Cotonou → Abomey est intact.
    $abomeyParakou = $segments->first(fn (array $s): bool => $s['origin_stop']['city'] === 'Abomey');
    $cotonouParakou = $segments->first(fn (array $s): bool => $s['origin_stop']['city'] === 'Cotonou' && $s['destination_stop']['city'] === 'Parakou');
    $cotonouAbomey = $segments->first(fn (array $s): bool => $s['destination_stop']['city'] === 'Abomey');

    expect($abomeyParakou['available_seats'])->toBe(1)
        ->and($cotonouParakou['available_seats'])->toBe(1)
        ->and($cotonouAbomey['available_seats'])->toBe(2);
});

it('quotes a segment on a departed departure at the onboard channel', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor, 'departed');
    [$cot, $abo] = [$world['stops'][0], $world['stops'][1]];

    $response = $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$world['departure']->uuid}/sale/quote",
        [
            'origin_stop_uuid' => $cot->uuid,
            'destination_stop_uuid' => $abo->uuid,
            'passenger_count' => 2,
        ],
    )->assertCreated();

    expect($response->json('data.channel'))->toBe('onboard')
        ->and($response->json('data.total_amount'))->toBe(3000)
        ->and($response->json('data.leg.base_amount'))->toBe(1500)
        ->and($response->json('data.expires_at'))->not->toBeNull();
});

it('rejects a quote whose segment is not on the trip or in the wrong order', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];

    // Sens inverse : Parakou → Cotonou.
    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$world['departure']->uuid}/sale/quote",
        ['origin_stop_uuid' => $par->uuid, 'destination_stop_uuid' => $cot->uuid],
    )->assertStatus(422)->assertJsonPath('error.code', 'invalid_segment');

    // Arrêt d'une autre ligne.
    $otherLine = Line::query()->create([
        'code' => 'OTHER-'.Str::upper(Str::random(4)), 'name' => 'Autre ligne', 'type' => 'nationale',
        'countries_crossed' => ['BJ'], 'distance_km' => 50, 'estimated_duration_minutes' => 60, 'status' => 'active',
    ]);
    $foreignStop = saleStop($otherLine, 'Allada Gare', 'Allada', 1, 0);

    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$world['departure']->uuid}/sale/quote",
        ['origin_stop_uuid' => $cot->uuid, 'destination_stop_uuid' => $foreignStop->uuid],
    )->assertStatus(422)->assertJsonPath('error.code', 'invalid_segment');
});

it('holds a seat at the onboard channel and replays the idempotency key without duplicate', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];
    $departure = $world['departure'];

    $quoteUuid = saleQuote($departure, $conductor, $cot, $par);
    $payload = [
        'itinerary_quote_uuid' => $quoteUuid,
        'idempotency_key' => 'onboard-'.Str::uuid(),
        'payer' => ['type' => 'personal', 'phone' => '+22997000010', 'name' => 'Awa Bio'],
        'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
    ];

    $first = $this->withHeaders(saleHeaders($conductor))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/sale/hold", $payload)
        ->assertCreated();

    $reservation = Reservation::query()->where('uuid', $first->json('data.uuid'))->firstOrFail();
    expect($reservation->channel)->toBe(ReservationChannel::Onboard)
        ->and($reservation->created_by_user_id)->toBe($conductor->id);

    // Le siège est bien bloqué sur le segment.
    $segment = $reservation->segments()->sole();
    expect($segment->seat_id)->toBe($world['seats'][0]->id)
        ->and($segment->origin_stop_id)->toBe($cot->id)
        ->and($segment->destination_stop_id)->toBe($par->id);

    // Rejeu identique : même réservation, aucun doublon.
    $replay = $this->withHeaders(saleHeaders($conductor))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/sale/hold", $payload)
        ->assertCreated();

    expect($replay->json('data.uuid'))->toBe($first->json('data.uuid'));
    expect(Reservation::query()->where('idempotency_key', $payload['idempotency_key'])->count())->toBe(1);

    // Le payeur est le voyageur, pas le convoyeur.
    expect($reservation->payer_user_id)->not->toBe($conductor->id);
});

it('refuses a hold on an already held seat', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];
    $departure = $world['departure'];

    $firstQuote = saleQuote($departure, $conductor, $cot, $par);
    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $firstQuote,
            'idempotency_key' => 'first-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000020', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertCreated();

    $secondQuote = saleQuote($departure, $conductor, $cot, $par);
    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $secondQuote,
            'idempotency_key' => 'second-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000021', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertStatus(409);
});

it('refuses a hold quoting another departure', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];

    // Même ligne, second départ affecté au MÊME convoyeur : le devis d'un
    // départ ne doit pas servir sur l'autre.
    $otherDeparture = Departure::query()->create([
        'line_id' => $world['line']->id, 'bus_id' => $world['bus']->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '14:00',
        'estimated_arrival_at' => now()->addDay()->addHours(6), 'status' => 'departed',
        'conductor_id' => $conductor->id,
    ]);

    $quoteUuid = saleQuote($world['departure'], $conductor, $cot, $par);

    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$otherDeparture->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quoteUuid,
            'idempotency_key' => 'cross-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000030', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertStatus(422)->assertJsonPath('error.code', 'invalid_segment');
});

it('requires the traveler phone as payer so tickets never land on the conductor account', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];

    $quoteUuid = saleQuote($world['departure'], $conductor, $cot, $par);

    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$world['departure']->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quoteUuid,
            'idempotency_key' => 'no-payer-'.Str::uuid(),
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertStatus(422)->assertJsonValidationErrors(['payer']);
});

it('records the traveler identity on the onboard hold', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];
    $departure = $world['departure'];

    $quoteUuid = saleQuote($departure, $conductor, $cot, $par);
    $hold = $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quoteUuid,
            'idempotency_key' => 'pax-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000040', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertCreated();

    $reservationUuid = $hold->json('data.uuid');

    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/{$reservationUuid}/passengers",
        ['passengers' => [[
            'passenger_index' => 0,
            'first_name' => 'Awa',
            'last_name' => 'Bio',
            'phone' => '+22997000040',
        ]]],
    )->assertOk();

    $passenger = Reservation::query()->where('uuid', $reservationUuid)->firstOrFail()->passengers()->sole();
    expect($passenger->first_name)->toBe('Awa')
        ->and($passenger->last_name)->toBe('Bio');
});

it('hides a reservation that belongs to another departure', function (): void {
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor);
    [$cot, , $par] = $world['stops'];

    $otherDeparture = Departure::query()->create([
        'line_id' => $world['line']->id, 'bus_id' => $world['bus']->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '14:00',
        'estimated_arrival_at' => now()->addDay()->addHours(6), 'status' => 'departed',
        'conductor_id' => $conductor->id,
    ]);

    $quoteUuid = saleQuote($world['departure'], $conductor, $cot, $par);
    $hold = $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$world['departure']->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quoteUuid,
            'idempotency_key' => 'other-dep-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000050', 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]],
        ],
    )->assertCreated();

    // La réservation appartient au premier départ : injoignable via le second.
    $this->withHeaders(saleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$otherDeparture->uuid}/sale/{$hold->json('data.uuid')}/passengers",
        ['passengers' => [['passenger_index' => 0, 'first_name' => 'Awa', 'last_name' => 'Bio']]],
    )->assertNotFound()->assertJsonPath('error.code', 'reservation_not_on_this_departure');
});

it('keeps the online sale window closed for a departed departure on the passenger channel', function (): void {
    // Non-régression : le contournement de la fenêtre de vente est
    // strictement conditionné au canal onboard. Le devis passager sur un
    // départ parti reste refusé.
    $conductor = saleUser('conductor');
    $world = saleWorld($conductor, 'departed');
    [$cot, , $par] = $world['stops'];

    $passenger = User::factory()->create();
    $passenger->assignRole('passenger');

    $this->actingAs($passenger)->postJson('/api/v1/bus/itinerary-quotes', [
        'legs' => [[
            'departure_uuid' => $world['departure']->uuid,
            'origin_stop_uuid' => $cot->uuid,
            'destination_stop_uuid' => $par->uuid,
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors(['departure_uuid']);
});

it('applies counter restrictions even to a dual role seller', function (): void {
    $seller = saleUser('agency_agent');
    $seller->assignRole('conductor');
    app(OperationsSettings::class)->terminalCounterEnabled = true;
    $world = saleWorld($seller);
    $this->withHeaders(saleHeaders($seller))->getJson("/api/v1/ops/departures/{$world['departure']->uuid}/sale/context")->assertUnprocessable();
});
