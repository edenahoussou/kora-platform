<?php

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Fabrique partagée des tests de vente convoyeur (MEZ-197) : paiement,
 * créances et reversements. Préfixe `onboardSale*` pour ne jamais
 * entrer en collision avec les helpers locaux des autres fichiers.
 */
function onboardSaleUser(string $role, ?int $agencyId = null): User
{
    $user = User::factory()->create(['agency_id' => $agencyId ?? Agency::factory()->create()->id]);
    $user->assignRole($role);

    return $user;
}

/** @return array<string, string> */
function onboardSaleHeaders(User $user, string $serial = 'P501-SALE-02'): array
{
    // Même raison que saleHeaders() : le garde mémorise l'utilisateur de
    // la requête précédente ; chaque jeu d'en-têtes repart d'un garde vierge.
    Auth::forgetGuards();

    return [
        'Authorization' => 'Bearer '.$user->createToken('device:field', ['*'], now()->addDay())->plainTextToken,
        'X-Terminal-Serial' => $serial,
    ];
}

function onboardSaleStop(Line $line, string $name, string $city, int $order, float $km): Stop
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

function onboardSaleFare(Line $line, Stop $origin, Stop $destination, int $amount): Fare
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
 * les trois couples, départ « departed » affecté au convoyeur donné.
 *
 * @return array{line: Line, stops: array{0: Stop, 1: Stop, 2: Stop}, bus: Bus, seats: array{0: Seat, 1: Seat}, departure: Departure}
 */
function onboardSaleWorld(User $conductor, string $status = 'departed'): array
{
    TerminalP501::query()->firstOrCreate(['serial_number' => 'P501-SALE-02']);

    $line = Line::query()->create([
        'code' => 'SPAY-'.Str::upper(Str::random(4)),
        'name' => 'Cotonou - Parakou',
        'type' => 'nationale',
        'countries_crossed' => ['BJ'],
        'distance_km' => 420,
        'estimated_duration_minutes' => 360,
        'status' => 'active',
    ]);

    $stops = [
        onboardSaleStop($line, 'Cotonou Gare', 'Cotonou', 1, 0),
        onboardSaleStop($line, 'Abomey Gare', 'Abomey', 2, 145),
        onboardSaleStop($line, 'Parakou Gare', 'Parakou', 3, 420),
    ];

    onboardSaleFare($line, $stops[0], $stops[1], 1500);
    onboardSaleFare($line, $stops[1], $stops[2], 3500);
    onboardSaleFare($line, $stops[0], $stops[2], 4500);

    $bus = Bus::query()->create([
        'registration_number' => 'SPAY-BUS-'.Str::random(4), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 2, 'status' => 'active',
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
        'stop_times' => [
            ['stop_uuid' => $stops[0]->uuid, 'arrival_minutes' => 0, 'departure_minutes' => 0],
            ['stop_uuid' => $stops[1]->uuid, 'arrival_minutes' => 150, 'departure_minutes' => 160],
            ['stop_uuid' => $stops[2]->uuid, 'arrival_minutes' => 360, 'departure_minutes' => 360],
        ],
    ]);

    return ['line' => $line, 'stops' => $stops, 'bus' => $bus, 'seats' => $seats, 'departure' => $departure];
}

/**
 * Chaîne complète de préparation : devis → hold → voyageurs. Retourne
 * l'UUID de la réservation prête à encaisser (canal onboard).
 */
function onboardHeldReservation(Departure $departure, User $conductor, Seat $seat, Stop $origin, Stop $destination, int $passengerIndex = 0): string
{
    $quote = test()->withHeaders(onboardSaleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/quote",
        [
            'origin_stop_uuid' => $origin->uuid,
            'destination_stop_uuid' => $destination->uuid,
            'passenger_count' => 1,
        ],
    )->assertCreated();

    $hold = test()->withHeaders(onboardSaleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/hold",
        [
            'itinerary_quote_uuid' => $quote->json('data.itinerary_quote_uuid'),
            'idempotency_key' => 'onboard-hold-'.Str::uuid(),
            'payer' => ['type' => 'personal', 'phone' => '+22997000'.random_int(100, 999), 'name' => 'Awa Bio'],
            'passengers' => [['passenger_index' => $passengerIndex, 'seat_uuid' => $seat->uuid]],
        ],
    )->assertCreated();

    $reservationUuid = (string) $hold->json('data.uuid');

    test()->withHeaders(onboardSaleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/{$reservationUuid}/passengers",
        ['passengers' => [[
            'passenger_index' => $passengerIndex,
            'first_name' => 'Awa',
            'last_name' => 'Bio',
            'phone' => '+22997000100',
        ]]],
    )->assertOk();

    return $reservationUuid;
}

/**
 * Encaisse une réservation tenue, en espèces par défaut. Retourne la
 * réponse HTTP pour assertions personnalisées.
 *
 * @param  array<string, mixed>  $overrides
 */
function onboardPay(
    Departure $departure,
    User $conductor,
    string $reservationUuid,
    array $overrides = [],
): TestResponse {
    $reservation = Reservation::query()->where('uuid', $reservationUuid)->firstOrFail();

    return test()->withHeaders(onboardSaleHeaders($conductor))->postJson(
        "/api/v1/ops/departures/{$departure->uuid}/sale/payment",
        array_merge([
            'reservation_uuid' => $reservationUuid,
            'method' => 'cash',
            'amount' => (int) $reservation->total_amount,
            'cash_received_amount' => (int) $reservation->total_amount,
            'payer_name' => 'Awa Bio',
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides),
    );
}

function onboardCashSession(User $user): CashSession
{
    $register = CashRegister::factory()->create(['agency_id' => $user->agency_id]);
    $session = CashSession::factory()->create(['agent_id' => $user->id, 'agency_id' => $user->agency_id, 'cash_register_id' => $register->id, 'expected_balance' => 0, 'opening_float' => 0]);
    CashLedger::factory()->create(['cash_session_id' => $session->id, 'opening_balance' => 0, 'expected_balance' => 0]);

    return $session;
}
