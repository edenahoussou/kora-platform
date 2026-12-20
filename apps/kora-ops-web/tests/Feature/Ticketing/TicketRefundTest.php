<?php

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\CompanyAccounts\Models\CompanyAccount;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Models\Wallet;
use Carbon\CarbonImmutable;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

/**
 * @return array<string, mixed>
 */
function refundScenario(array $overrides = []): array
{
    test()->seed(KoraBusRolePermissionSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole($overrides['role'] ?? 'agency_manager');
    $agency = Agency::create(['code' => 'RFD01', 'name' => 'Agence remboursement', 'city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active']);
    if ($overrides['agency'] ?? true) {
        $actor->agency()->associate($agency);
        $actor->save();
    }
    $payer = ($overrides['payer'] ?? true) ? User::factory()->create() : null;
    $company = $overrides['company'] ?? null;

    $originPhysical = PhysicalStop::create(['name' => 'Cotonou remboursement', 'city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active']);
    $destinationPhysical = PhysicalStop::create(['name' => 'Parakou remboursement', 'city' => 'Parakou', 'country' => 'BJ', 'status' => 'active']);
    $line = Line::create(['code' => 'R'.Str::upper(Str::random(5)), 'name' => 'Cotonou-Parakou', 'status' => 'active']);
    $origin = Stop::create(['line_id' => $line->id, 'physical_stop_id' => $originPhysical->id, 'name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'status' => 'active']);
    $destination = Stop::create(['line_id' => $line->id, 'physical_stop_id' => $destinationPhysical->id, 'name' => 'Parakou', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'status' => 'active']);
    $bus = Bus::create(['registration_number' => 'BJ-RFD-01', 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 4, 'status' => 'active']);
    $seats = collect(range(1, 4))->map(fn (int $number): Seat => Seat::create([
        'bus_id' => $bus->id,
        'code' => (string) $number,
        'type' => 'standard',
        'sellable' => true,
        'status' => 'active',
    ]));
    $departure = Departure::create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'departure_date' => now()->addDays(2)->toDateString(),
        'departure_time' => '08:00',
        'scheduled_at' => CarbonImmutable::now('Africa/Porto-Novo')->addDays(2)->setTime(8, 0),
        'departure_timezone' => 'Africa/Porto-Novo',
        'stop_times' => [
            ['stop_uuid' => $origin->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null, 'timezone' => 'Africa/Porto-Novo'],
            ['stop_uuid' => $destination->uuid, 'departure_minutes' => null, 'arrival_minutes' => 300, 'timezone' => 'Africa/Porto-Novo'],
        ],
        'estimated_arrival_at' => CarbonImmutable::now('Africa/Porto-Novo')->addDays(2)->setTime(13, 0),
        'status' => 'scheduled',
    ]);
    Fare::create(['line_id' => $line->id, 'origin_stop_id' => $origin->id, 'destination_stop_id' => $destination->id, 'base_amount' => 7000, 'currency' => 'XOF', 'effective_from' => '2026-01-01', 'status' => 'active']);

    $total = (int) ($overrides['total'] ?? 7000);
    $reservation = Reservation::create([
        'created_by_user_id' => $actor->id,
        'payer_user_id' => $payer?->id,
        'payer_type' => $company === null ? 'personal' : 'company',
        'company_account_id' => $company?->id,
        'selling_agency_id' => $agency->id,
        'status' => 'ticketed',
        'total_amount' => $total,
        'currency' => 'XOF',
        'channel' => $overrides['channel'] ?? 'counter',
        'total_snapshot' => ['passenger_allocations' => $overrides['allocations'] ?? [$total]],
        'ticket_issuance_status' => 'issued',
        'ticket_issued_at' => now(),
    ]);

    $passenger = refundAddPassenger($reservation, $departure, $origin, $destination, $seats[0], 0);
    $payment = Payment::create([
        'reservation_id' => $reservation->id,
        'method' => $overrides['method'] ?? PaymentMethod::Cash,
        'provider' => $overrides['provider'] ?? 'cash',
        'provider_reference' => $overrides['provider_reference'] ?? 'cash-'.uniqid(),
        'idempotency_key' => 'refund-pay-'.uniqid(),
        'amount' => $total,
        'currency' => 'XOF',
        'status' => PaymentStatus::Confirmed,
        'payer_name' => $payer?->name ?? ($overrides['payer_name'] ?? null),
        'verified_by' => $actor->id,
        'verified_at' => now(),
        'confirmed_at' => now(),
    ]);

    return compact(
        'actor', 'agency', 'payer', 'company', 'reservation', 'passenger',
        'payment', 'departure', 'origin', 'destination', 'seats',
    );
}

function refundAddPassenger(
    Reservation $reservation,
    Departure $departure,
    Stop $origin,
    Stop $destination,
    Seat $seat,
    int $index,
): array {
    $passenger = ReservationPassenger::create([
        'reservation_id' => $reservation->id,
        'first_name' => 'Voyageur',
        'last_name' => (string) ($index + 1),
        'phone' => '+22901970000'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
        'passenger_index' => $index,
        'status' => 'active',
    ]);
    $segment = ReservationSegment::create([
        'reservation_id' => $reservation->id,
        'reservation_passenger_id' => $passenger->id,
        'departure_id' => $departure->id,
        'seat_id' => $seat->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'origin_stop_order' => 1,
        'destination_stop_order' => 2,
        'leg_order' => 1,
        'direction' => 'outbound',
        'passenger_index' => $index,
        'status' => 'ticketed',
    ]);
    $ticket = Ticket::create([
        'reservation_id' => $reservation->id,
        'reservation_passenger_id' => $passenger->id,
        'qr_code' => 'legacy-qr-'.Str::lower(Str::random(8)),
        'short_code' => 'KR'.Str::upper(Str::random(6)),
        'status' => TicketStatus::Issued,
        'issued_at' => now(),
    ]);

    return compact('passenger', 'segment', 'ticket');
}

function openRefundCashDesk(User $agent, Agency $agency): CashLedger
{
    $register = CashRegister::factory()->create(['agency_id' => $agency->id]);
    $session = CashSession::factory()->create([
        'agent_id' => $agent->id,
        'agency_id' => $agency->id,
        'cash_register_id' => $register->id,
        'opening_float' => 10000,
        'expected_balance' => 10000,
    ]);

    return CashLedger::factory()->create([
        'cash_session_id' => $session->id,
        'opening_balance' => 10000,
        'expected_balance' => 10000,
    ]);
}

it('prepares and settles a wallet refund for the payer', function (): void {
    $scenario = refundScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))
        ->assertOk()
        ->json();

    expect($preview['options'])->toContain('wallet_cash')
        ->and($preview['amount'])->toBe(7000);

    $response = $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'customer',
        'destination' => 'wallet_cash',
    ])->assertOk()->json();

    $refund = PaymentRefund::query()->where('reference', $response['reference'])->firstOrFail();
    $wallet = Wallet::query()->where('user_id', $scenario['payer']->id)->firstOrFail();
    $scenario['passenger']['ticket']->refresh();
    $scenario['passenger']['passenger']->refresh();

    expect($refund->destination->value)->toBe('wallet_cash')
        ->and($refund->metadata['wallet_uuid'])->toBe($wallet->uuid)
        ->and($refund->metadata['wallet_cash'])->toBe(7000)
        ->and($scenario['passenger']['ticket']->status)->toBe(TicketStatus::Refunded)
        ->and($scenario['passenger']['passenger']->status)->toBe('cancelled')
        ->and($scenario['passenger']['passenger']->refunded_amount)->toBe(7000)
        ->and($wallet->cash_balance)->toBe(7000);
});

it('posts a cash refund to the selling agency open cash desk', function (): void {
    $scenario = refundScenario();
    $ledger = openRefundCashDesk($scenario['actor'], $scenario['agency']);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))
        ->assertOk()
        ->json();

    expect($preview['options'])->toContain('agency_cash');

    $response = $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'schedule',
        'destination' => 'agency_cash',
    ])->assertOk()->json();

    $refund = PaymentRefund::query()->where('reference', $response['reference'])->firstOrFail();
    $ledger->refresh();
    $ledger->cashSession->refresh();

    expect($refund->destination->value)->toBe('agency_cash')
        ->and($refund->metadata['cash_movement_uuid'])->not->toBeNull()
        ->and($ledger->expected_balance)->toBe(3000)
        ->and($ledger->cashSession->expected_balance)->toBe(3000)
        ->and($ledger->cashSession->total_cash)->toBe(0);
});

it('preserves the other passengers in the reservation', function (): void {
    $scenario = refundScenario([
        'total' => 14000,
        'allocations' => [7000, 7000],
    ]);
    $other = refundAddPassenger(
        $scenario['reservation'], $scenario['departure'], $scenario['origin'],
        $scenario['destination'], $scenario['seats'][1], 1,
    );
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'customer',
        'destination' => 'wallet_cash',
    ])->assertOk();

    $other['passenger']->refresh();
    $other['segment']->refresh();
    $other['ticket']->refresh();
    $scenario['reservation']->refresh();

    expect($other['passenger']->status)->toBe('active')
        ->and($other['segment']->status->value)->toBe('ticketed')
        ->and($other['ticket']->status)->toBe(TicketStatus::Issued)
        ->and($scenario['reservation']->status->value)->toBe('ticketed');
});

it('records an external provider refund with a required attestation', function (): void {
    $scenario = refundScenario([
        'role' => 'daf',
        'agency' => false,
        'payer' => false,
        'payer_name' => 'Client en ligne',
        'channel' => 'online',
        'method' => PaymentMethod::MobileMoney,
        'provider' => 'kkiapay',
        'provider_reference' => 'KKP-123',
    ]);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))
        ->assertOk()
        ->json();

    expect($preview['options'])->toBe(['provider_external']);

    $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'fraud',
        'destination' => 'provider_external',
    ])->assertUnprocessable();

    $response = $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'fraud',
        'destination' => 'provider_external',
        'reference' => 'kkp-refund-99',
        'attested' => true,
    ])->assertOk()->json();

    $refund = PaymentRefund::query()->where('reference', $response['reference'])->firstOrFail();

    expect($refund->destination->value)->toBe('provider_external')
        ->and($refund->external_provider)->toBe('kkiapay')
        ->and($refund->external_reference)->toBe('KKP-REFUND-99');
});

it('restores a company purchase to company credit', function (): void {
    $company = CompanyAccount::create([
        'name' => 'Entreprise remboursement',
        'type' => 'company',
        'reference' => 'ENT-RFD',
        'monthly_credit_limit' => 100000,
        'status' => 'active',
    ]);
    $scenario = refundScenario([
        'payer' => false,
        'payer_name' => 'Entreprise remboursement',
        'company' => $company,
        'method' => PaymentMethod::CompanyCredit,
        'provider' => 'company_credit',
    ]);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))
        ->assertOk()
        ->json();

    expect($preview['options'])->toBe(['company_credit']);

    $response = $this->postJson(route('tickets.refund', $scenario['passenger']['ticket']), [
        'quote' => $preview['quote'],
        'reason' => 'customer',
        'destination' => 'company_credit',
    ])->assertOk()->json();

    $refund = PaymentRefund::query()->where('reference', $response['reference'])->firstOrFail();

    expect($refund->destination->value)->toBe('company_credit')
        ->and((int) $company->creditTransactions()->where('type', 'refund')->sum('amount'))->toBe(7000);
});

it('forbids another agency from settling a counter sale', function (): void {
    $scenario = refundScenario();
    $foreignAgency = Agency::create(['code' => 'RFD02', 'name' => 'Autre agence', 'city' => 'Parakou', 'country' => 'BJ', 'status' => 'active']);
    $foreignManager = User::factory()->create(['agency_id' => $foreignAgency->id]);
    $foreignManager->assignRole('agency_manager');
    $this->actingAs($foreignManager);

    $this->getJson(route('tickets.refund-preview', $scenario['passenger']['ticket']))
        ->assertForbidden();
});
