<?php

use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Fiscalization\Models\FiscalInvoice;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Settings\Settings\OperationsSettings;
use App\Modules\Ticketing\Actions\IssueCounterSaleTicketsAction;
use App\Modules\Ticketing\Data\TicketIssuanceStatus;
use App\Modules\Ticketing\Models\Ticket;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    app(OperationsSettings::class)->onboardSalesEnabled = true;
});

it('sells a seat onboard for cash, issues the ticket and tracks the crew receivable', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $reservation = Reservation::query()->where('uuid', $reservationUuid)->firstOrFail();
    $total = (int) $reservation->total_amount;

    $response = onboardPay($departure, $conductor, $reservationUuid, [
        'cash_received_amount' => $total + 500,
    ])->assertCreated();

    // Paiement confirmé, monnaie calculée côté serveur.
    $payment = Payment::query()->where('uuid', $response->json('data.payment.uuid'))->firstOrFail();
    expect($payment->method)->toBe(PaymentMethod::Cash)
        ->and($payment->status)->toBe(PaymentStatus::Confirmed)
        ->and($payment->provider)->toBe('cash')
        ->and((int) $payment->amount)->toBe($total)
        ->and((int) $payment->cash_received_amount)->toBe($total + 500)
        ->and((int) $payment->change_amount)->toBe(500)
        ->and($payment->cash_session_id)->toBeNull()
        ->and($payment->verified_by)->toBe($conductor->id);

    // Le billet est émis dans la foulée (jamais de succès sans billet).
    $reservation->refresh();
    expect($reservation->status)->toBe(ReservationStatus::Ticketed);
    expect(Ticket::query()->where('reservation_id', $reservation->id)->count())->toBe(1);
    expect($response->json('data.tickets'))->toHaveCount(1);

    // La créance espèces suit le convoyeur, pas une caisse d'agence.
    $receivable = OnboardReceivable::query()->where('payment_id', $payment->id)->sole();
    expect($receivable->kind)->toBe(OnboardReceivableKind::CashDue)
        ->and($receivable->status)->toBe(OnboardReceivableStatus::Pending)
        ->and($receivable->conductor_user_id)->toBe($conductor->id)
        ->and($receivable->departure_id)->toBe($departure->id)
        ->and((int) $receivable->amount)->toBe($total)
        ->and($receivable->verification_status)->toBeNull();

    // Même circuit fiscal que le guichet : facture interne en attente.
    expect(FiscalInvoice::query()->where('reservation_id', $reservation->id)->exists())->toBeTrue();
});

it('records a declared mobile money sale without any PSP checkout', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);

    $response = onboardPay($departure, $conductor, $reservationUuid, [
        'method' => 'mobile_money',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-884512',
        'payer_phone' => '+22997000100',
        'cash_received_amount' => null,
    ])->assertCreated();

    $payment = Payment::query()->where('uuid', $response->json('data.payment.uuid'))->firstOrFail();
    expect($payment->method)->toBe(PaymentMethod::MobileMoney)
        ->and($payment->provider)->toBe('mtn_momo')
        ->and($payment->provider_reference)->toBe('MM-884512')
        ->and($payment->status)->toBe(PaymentStatus::Confirmed);

    // La déclaration reste à rapprocher : distincte d'une dette espèces.
    $receivable = OnboardReceivable::query()->where('payment_id', $payment->id)->sole();
    expect($receivable->kind)->toBe(OnboardReceivableKind::MomoDeclared)
        ->and($receivable->verification_status)->toBe(OnboardMomoVerificationStatus::Pending);
});

it('replays the same idempotency key without a second payment or receivable', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $key = (string) Str::uuid();

    $first = onboardPay($departure, $conductor, $reservationUuid, ['idempotency_key' => $key])->assertCreated();
    $replay = onboardPay($departure, $conductor, $reservationUuid, ['idempotency_key' => $key])->assertCreated();

    expect($replay->json('data.payment.uuid'))->toBe($first->json('data.payment.uuid'));
    expect(Payment::query()->where('idempotency_key', $key)->count())->toBe(1);
    expect(OnboardReceivable::query()->count())->toBe(1);
    expect(Ticket::query()->count())->toBe(1);
});

it('rejects the same idempotency key replayed with a different payload', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $key = (string) Str::uuid();
    $reservation = Reservation::query()->where('uuid', $reservationUuid)->firstOrFail();

    onboardPay($departure, $conductor, $reservationUuid, ['idempotency_key' => $key])->assertCreated();

    onboardPay($departure, $conductor, $reservationUuid, [
        'idempotency_key' => $key,
        'cash_received_amount' => (int) $reservation->total_amount + 9999,
    ])->assertUnprocessable();

    expect(Payment::query()->count())->toBe(1);
});

it('rejects an amount that does not match the server total', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);

    onboardPay($departure, $conductor, $reservationUuid, ['amount' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount']);

    expect(Payment::query()->count())->toBe(0);
});

it('rejects insufficient cash received', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);

    onboardPay($departure, $conductor, $reservationUuid, ['cash_received_amount' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cash_received_amount']);
});

it('refuses payment on a reservation of another departure or another channel', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    // Réservation passager « online » sur le même départ : le canal
    // passager ne passe JAMAIS par l'encaissement de bord.
    $passengerReservation = Reservation::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'channel' => ReservationChannel::Online,
        'status' => ReservationStatus::Held,
        'total_amount' => 4500,
        'currency' => 'XOF',
        'expires_at' => now()->addHour(),
        'created_by_user_id' => $conductor->id,
    ]);

    onboardPay($departure, $conductor, (string) $passengerReservation->uuid)
        ->assertNotFound()
        ->assertJsonPath('error.code', 'reservation_not_on_this_departure');
});

it('refuses to encash a hold opened by a seller of another agency', function (): void {
    // La vente n'est plus liée à une affectation : un convoyeur peut ouvrir
    // et encaisser sur n'importe quel départ. Ce qui reste protégé, c'est la
    // réservation elle-même — un vendeur ne peut pas encaisser le hold d'un
    // vendeur d'une autre agence.
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);

    $stranger = onboardSaleUser('conductor', Agency::factory()->create()->id);
    onboardPay($departure, $stranger, $reservationUuid)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reservation']);
});

it('credits the counter session and never creates a receivable for a terminal agent', function (): void {
    app(OperationsSettings::class)->terminalCounterEnabled = true;
    app(OperationsSettings::class)->onboardSalesEnabled = false;
    $agent = onboardSaleUser('agency_agent');
    $session = onboardCashSession($agent);
    $world = onboardSaleWorld($agent, 'scheduled');
    $departure = $world['departure'];
    $departure->update(['departure_date' => now()->addDay()->toDateString()]);
    $uuid = onboardHeldReservation($departure, $agent, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $agent, $uuid)->assertCreated()->assertJsonPath('data.receivable', null);
    expect((int) $session->refresh()->expected_balance)->toBe(4500);
    $this->assertDatabaseHas('reservations', ['uuid' => $uuid, 'channel' => 'counter', 'sale_support' => 'p501']);
    $this->assertDatabaseHas('payments', ['cash_session_id' => $session->id, 'sale_support' => 'p501']);
    $this->assertDatabaseCount('onboard_receivables', 0);
});

it('returns 404 on every sale endpoint when the feature flag is off', function (): void {
    app(OperationsSettings::class)->onboardSalesEnabled = false;

    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $this->withHeaders(onboardSaleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sale/context")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'feature_disabled');
});

it('summarizes the conductor sales on the departure', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    // Une vente espèces (4500) et une vente MoMo déclaré (4500).
    $cashReservation = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $conductor, $cashReservation)->assertCreated();

    $momoReservation = onboardHeldReservation($departure, $conductor, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $conductor, $momoReservation, [
        'method' => 'mobile_money',
        'mobile_money_network' => 'moov_flooz',
        'provider_reference' => 'MV-100',
        'payer_phone' => '+22997000200',
        'cash_received_amount' => null,
    ])->assertCreated();

    $response = $this->withHeaders(onboardSaleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sales")
        ->assertOk();

    expect($response->json('data.tickets_count'))->toBe(2)
        ->and($response->json('data.cash_total'))->toBe(4500)
        ->and($response->json('data.momo_declared_total'))->toBe(4500)
        ->and($response->json('data.cash_outstanding'))->toBe(4500)
        ->and($response->json('data.momo_pending_verification'))->toBe(4500)
        ->and($response->json('data.momo_verified'))->toBe(0);
});

it('refuses the payment when the hold has expired', function (): void {
    $conductor = onboardSaleUser('conductor');
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $reservationUuid = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);

    // Expiration forcée du hold.
    Reservation::query()->where('uuid', $reservationUuid)->update(['expires_at' => now()->subMinute()]);

    onboardPay($departure, $conductor, $reservationUuid)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reservation']);

    // Comme au guichet, la validation échoue dans la transaction : la
    // réservation n'est pas marquée expirée et aucun paiement n'est créé.
    expect(Payment::query()->count())->toBe(0);
});

it('reserves a deposit reference once per network across agencies and permits its exact retry', function (): void {
    $seller = onboardSaleUser('conductor', Agency::factory()->create()->id);
    $other = onboardSaleUser('conductor', Agency::factory()->create()->id);
    $world = onboardSaleWorld($seller);
    $departure = $world['departure'];
    $first = onboardHeldReservation($departure, $seller, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $second = onboardHeldReservation($departure, $other, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    $deposit = [
        'method' => 'mobile_money',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-RETRY',
        'payer_phone' => '+22997000100',
        'cash_received_amount' => null,
        'idempotency_key' => (string) Str::uuid(),
    ];

    onboardPay($departure, $seller, $first, $deposit)->assertCreated();
    onboardPay($departure, $seller, $first, $deposit)->assertCreated();
    onboardPay($departure, $other, $first, $deposit)->assertUnprocessable();
    $deposit['idempotency_key'] = (string) Str::uuid();
    onboardPay($departure, $other, $second, $deposit)->assertUnprocessable()->assertJsonValidationErrors('provider_reference');
    expect(OnboardReceivable::count())->toBe(1)->and(Ticket::count())->toBe(1);
    $deposit['mobile_money_network'] = 'moov_flooz';
    onboardPay($departure, $other, $second, $deposit)->assertCreated();
});

it('recovers an interrupted issuance on retry without charging twice', function (): void {
    $seller = onboardSaleUser('conductor');
    $world = onboardSaleWorld($seller);
    $departure = $world['departure'];
    $uuid = onboardHeldReservation($departure, $seller, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $payload = ['idempotency_key' => (string) Str::uuid()];
    $this->mock(IssueCounterSaleTicketsAction::class)
        ->shouldReceive('execute')->once()->andThrow(new RuntimeException('Émission interrompue'));
    onboardPay($departure, $seller, $uuid, $payload)->assertStatus(503);
    $this->app->forgetInstance(IssueCounterSaleTicketsAction::class);
    expect(Reservation::where('uuid', $uuid)->sole()->ticket_issuance_status)->toBe(TicketIssuanceStatus::Failed);
    expect(Ticket::count())->toBe(0);
    onboardPay($departure, $seller, $uuid, $payload)->assertCreated()->assertJsonCount(1, 'data.tickets');
    onboardPay($departure, $seller, $uuid, $payload)->assertCreated();
    expect(Payment::count())->toBe(1)->and(OnboardReceivable::count())->toBe(1)->and(Ticket::count())->toBe(1);
});

it('retrieves the same financial session while sales are disabled and protects other agencies', function (): void {
    $agent = onboardSaleUser('agency_agent');
    onboardSaleWorld($agent);
    $session = onboardCashSession($agent);
    $this->withHeaders(onboardSaleHeaders($agent))->getJson('/api/v1/ops/cash/session')->assertOk()->assertJsonPath('data.uuid', $session->uuid);
    $this->withHeaders(onboardSaleHeaders($agent))->getJson('/api/v1/ops/cash/context')->assertOk()->assertJsonPath('data.enabled', false);
    $this->withHeaders(onboardSaleHeaders($agent))->getJson('/api/v1/ops/cash/operations')->assertOk();
    $other = onboardCashSession(onboardSaleUser('agency_agent'));
    $this->withHeaders(onboardSaleHeaders($agent))->getJson('/api/v1/ops/cash/sessions/'.$other->uuid)->assertForbidden();
});
