<?php

use App\Models\User;
use App\Modules\Booking\Actions\ExpireSeatHoldsAction;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\Notifications\Data\OpsNotificationType;
use App\Modules\Notifications\Models\OpsNotification;
use App\Modules\Notifications\Models\OpsNotificationDelivery;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Payments\Actions\ConfirmPaymentAction;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Ticketing\Data\TicketIssuanceStatus;
use App\Modules\Ticketing\Jobs\IssueReservationTicketsJob;
use App\Modules\Ticketing\Models\Ticket;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kkiapay\Kkiapay;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Mail::fake();
    Queue::fake();
    $this->travelTo('2026-12-20 09:00:00');

    $settings = app(IntegrationsSettings::class);
    $settings->kkiapayEnabled = true;
    $settings->kkiapayPublicKey = 'kpk-test-public';
    $settings->kkiapayPrivateKey = 'ksk-test-private';
    $settings->kkiapaySecretKey = 'ksek-test-secret';
    $settings->kkiapayEnvironment = 'sandbox';
    $settings->kkiapayWebhookSecret = 'webhook-secret';
    $settings->save();

    User::factory()->create()->assignRole(SystemRole::SystemAdmin->value);
});

/** @param list<string> $seatCodes */
function safetyWorld(array $seatCodes = ['1A', '1B', '2A']): array
{
    $line = Line::query()->create([
        'code' => 'SAFE-L1', 'name' => 'Cotonou - Parakou', 'countries_crossed' => ['BJ'],
        'distance_km' => 450, 'estimated_duration_minutes' => 360, 'status' => 'active',
    ]);
    $stops = collect(['Cotonou', 'Parakou'])->map(fn (string $city, int $index): Stop => Stop::query()->create([
        'line_id' => $line->id,
        'physical_stop_id' => PhysicalStop::query()->create(['name' => $city.' Safety', 'city' => $city, 'country' => 'BJ', 'status' => 'active'])->id,
        'name' => $city, 'city' => $city, 'country' => 'BJ',
        'stop_order' => $index + 1, 'km_from_origin' => $index * 450, 'status' => 'active',
    ]));
    $bus = Bus::query()->create([
        'registration_number' => 'SAFE-BUS', 'brand' => 'KORA', 'model' => 'Coach',
        'seat_count' => count($seatCodes), 'status' => 'active',
    ]);
    $seats = collect($seatCodes)->mapWithKeys(fn (string $code): array => [$code => Seat::query()->create([
        'bus_id' => $bus->id, 'code' => $code, 'type' => 'standard', 'sellable' => true, 'status' => 'active',
    ])]);
    $departure = Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id, 'departure_date' => '2026-12-22',
        'departure_time' => '08:00', 'estimated_arrival_at' => '2026-12-22 14:00:00', 'status' => 'scheduled',
    ]);

    return ['origin' => $stops[0], 'destination' => $stops[1], 'seats' => $seats, 'departure' => $departure];
}

/** @param list<string> $seatCodes */
function safetyReservation(array $world, array $seatCodes = ['1A'], ReservationStatus $status = ReservationStatus::Held): Reservation
{
    $user = User::factory()->create();
    $reservation = Reservation::query()->create([
        'created_by_user_id' => $user->id, 'payer_user_id' => $user->id, 'status' => $status,
        'total_amount' => 15000, 'currency' => 'XOF', 'channel' => 'mobile', 'expires_at' => now()->addMinutes(15),
    ]);

    foreach ($seatCodes as $index => $code) {
        $passenger = ReservationPassenger::query()->create([
            'reservation_id' => $reservation->id, 'passenger_index' => $index,
            'first_name' => 'Passager', 'last_name' => 'Test'.$index, 'phone' => '+2290197421860', 'status' => 'active',
        ]);
        ReservationSegment::query()->create([
            'reservation_id' => $reservation->id, 'reservation_passenger_id' => $passenger->id, 'passenger_index' => $index,
            'departure_id' => $world['departure']->id, 'seat_id' => $world['seats'][$code]->id,
            'origin_stop_id' => $world['origin']->id, 'destination_stop_id' => $world['destination']->id,
            'origin_stop_order' => 1, 'destination_stop_order' => 2,
            'status' => ReservationSegmentStatus::from($status->value),
        ]);
    }

    return $reservation;
}

function safetyPayment(Reservation $reservation): Payment
{
    return Payment::query()->create([
        'reservation_id' => $reservation->id, 'method' => 'mobile_money', 'provider' => 'kkiapay',
        'idempotency_key' => (string) Str::uuid(), 'amount' => 15000, 'provider_amount' => 15000,
        'currency' => 'XOF', 'status' => PaymentStatus::Pending,
    ]);
}

/** @param array<string, array<string, mixed>> $transactions */
function kkiapayKnows(array $transactions): void
{
    app()->instance(Kkiapay::class, Mockery::mock(Kkiapay::class, function (MockInterface $mock) use ($transactions): void {
        foreach ($transactions as $id => $transaction) {
            $mock->shouldReceive('verifyTransaction')->with($id)->andReturn((object) ($transaction + ['transactionId' => $id]));
        }
    }));
}

/** @return array<string, mixed> */
function kkiapaySuccess(Payment $payment, array $overrides = []): array
{
    return array_merge(['status' => 'SUCCESS', 'amount' => 15000, 'partnerId' => $payment->uuid], $overrides);
}

function kkiapayWebhook(Payment $payment, string $transactionId): TestResponse
{
    return test()->postJson('/api/v1/payments/webhook/kkiapay', [
        'transactionId' => $transactionId,
        'partnerId' => $payment->uuid,
    ], ['x-kkiapay-secret' => 'webhook-secret'])->assertOk();
}

function issueSafetyTickets(Reservation $reservation): void
{
    app()->call([new IssueReservationTicketsJob($reservation->id), 'handle']);
}

/** @return list<string> */
function settlementAlerts(): array
{
    return OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::PaymentNeedsSettlement->value)
        ->orderBy('id')->get()->map(fn (OpsNotificationEvent $event): string => $event->data['reason'])->all();
}

/** @return list<string> */
function seatCodesOf(Reservation $reservation): array
{
    return $reservation->segments()->with('seat')->orderBy('passenger_index')->get()->pluck('seat.code')->all();
}

it('never confirms a successful transaction that does not match the payment', function (array $overrides, string $reason): void {
    $reservation = safetyReservation(safetyWorld());
    $payment = safetyPayment($reservation);
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment, $overrides)]);

    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'pending');
    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'pending');

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Held)
        ->and(settlementAlerts())->toBe([$reason]);
    Queue::assertNotPushed(IssueReservationTicketsJob::class);
})->with([
    'amount too low' => [['amount' => 100], 'amount_mismatch'],
    'amount too high' => [['amount' => 15001], 'amount_mismatch'],
    'no amount' => [['amount' => null], 'amount_missing'],
    'no KORA reference' => [['partnerId' => null], 'partner_missing'],
]);

it('alerts the administrators in the application and by e-mail without exposing the amount', function (): void {
    $payment = safetyPayment(safetyReservation(safetyWorld()));
    $payment->forceFill(['uuid' => '00000000-0000-4000-8000-000000000137'])->save();
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment, ['amount' => 137])]);

    kkiapayWebhook($payment, 'tx-1');

    $event = OpsNotificationEvent::query()->where('type', OpsNotificationType::PaymentNeedsSettlement->value)->sole();
    expect($event->severity->value)->toBe('critical')
        ->and($event->message)->toContain($payment->reservation->reference)
        ->and($event->data)->toEqual([
            'reservation_uuid' => $payment->reservation->uuid,
            'reference' => $payment->reservation->reference,
            'payment_uuid' => $payment->uuid,
            'departure_uuid' => $payment->reservation->primaryDeparture()->uuid,
            'reason' => 'amount_mismatch',
        ])
        ->and(str_replace($payment->reservation->reference, '', $event->message))->not->toContain('137', '15000', '15 000')
        ->and(OpsNotification::query()->where('event_id', $event->id)->count())->toBe(1)
        ->and(OpsNotificationDelivery::query()->where('event_id', $event->id)->where('channel', 'mail')->count())->toBe(1);
});

it('still confirms the right transaction after a wrong one', function (): void {
    $reservation = safetyReservation(safetyWorld());
    $payment = safetyPayment($reservation);
    kkiapayKnows(['wrong' => kkiapaySuccess($payment, ['amount' => 100]), 'right' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'wrong');
    kkiapayWebhook($payment, 'right')->assertJsonPath('status', 'confirmed');

    expect($payment->fresh()->provider_transaction_id)->toBe('right')
        ->and($payment->fresh()->provider_payload)->not->toHaveKey('verification_issue');
});

it('issues the ticket when a new attempt succeeds after a failure', function (string $channel): void {
    $reservation = safetyReservation(safetyWorld());
    $payment = safetyPayment($reservation);
    kkiapayKnows(['tx-1' => ['status' => 'FAILED', 'partnerId' => $payment->uuid], 'tx-2' => kkiapaySuccess($payment)]);
    Sanctum::actingAs($reservation->creator ?? User::query()->findOrFail($reservation->created_by_user_id));

    $send = fn (string $transactionId): TestResponse => $channel === 'webhook'
        ? kkiapayWebhook($payment, $transactionId)
        : test()->postJson("/api/v1/payments/{$payment->uuid}/verify", ['transaction_id' => $transactionId])->assertOk();

    $send('tx-1');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Expired);

    $send('tx-2');
    issueSafetyTickets($reservation);

    expect($payment->fresh())
        ->status->toBe(PaymentStatus::Confirmed)
        ->provider_transaction_id->toBe('tx-2')
        ->failure_code->toBeNull()
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ticketed)
        ->and($reservation->segments()->sole()->released_at)->toBeNull()
        ->and(seatCodesOf($reservation))->toBe(['1A'])
        ->and(Ticket::query()->where('reservation_id', $reservation->id)->count())->toBe(1)
        ->and(settlementAlerts())->toBe([]);
})->with(['webhook', 'application']);

it('honours a payment that succeeds after the passenger cancelled it', function (): void {
    $reservation = safetyReservation(safetyWorld());
    $payment = safetyPayment($reservation);
    $payment->update(['status' => PaymentStatus::Cancelled]);
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'confirmed')->assertJsonPath('reservation_status', 'paid');
});

it('gives another free seat when the original one was sold meanwhile', function (): void {
    $world = safetyWorld();
    $reservation = safetyReservation($world);
    $payment = safetyPayment($reservation);
    $this->travel(20)->minutes();
    app(ExpireSeatHoldsAction::class)->handle();
    $other = safetyReservation($world, ['1A'], ReservationStatus::Ticketed);
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'confirmed');
    issueSafetyTickets($reservation);
    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'confirmed');

    expect(seatCodesOf($reservation))->toBe(['1B'])
        ->and(seatCodesOf($other))->toBe(['1A'])
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::Ticketed)
        ->and(Ticket::query()->where('reservation_id', $reservation->id)->count())->toBe(1)
        ->and(settlementAlerts())->toBe([]);
    Queue::assertPushed(IssueReservationTicketsJob::class, 1);
});

it('moves only the passenger whose seat was sold', function (): void {
    $world = safetyWorld();
    $reservation = safetyReservation($world, ['1A', '1B']);
    $payment = safetyPayment($reservation);
    $this->travel(20)->minutes();
    app(ExpireSeatHoldsAction::class)->handle();
    safetyReservation($world, ['1A'], ReservationStatus::Ticketed);
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'tx-1');
    issueSafetyTickets($reservation);

    expect(seatCodesOf($reservation))->toBe(['2A', '1B'])
        ->and(Ticket::query()->where('reservation_id', $reservation->id)->count())->toBe(2);
});

it('issues nothing and alerts once when the trip cannot be served any more', function (string $case): void {
    $world = safetyWorld(['1A', '1B']);
    $reservation = safetyReservation($world, ['1A', '1B']);
    $payment = safetyPayment($reservation);
    $this->travel(20)->minutes();
    app(ExpireSeatHoldsAction::class)->handle();
    match ($case) {
        'no_seat' => safetyReservation($world, ['1A'], ReservationStatus::Ticketed),
        'departure_closed' => $world['departure']->update(['status' => 'departed']),
        'reservation_cancelled' => $reservation->update(['status' => ReservationStatus::Cancelled]),
    };
    $statusBefore = $reservation->fresh()->status;
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'failed');
    kkiapayWebhook($payment, 'tx-1')->assertJsonPath('status', 'failed');

    expect($payment->fresh())
        ->failure_code->toBe(ConfirmPaymentAction::REQUIRES_OPS)
        ->provider_transaction_id->toBe('tx-1')
        ->failure_message->toContain('Ne payez pas une seconde fois')
        ->and($reservation->fresh()->status)->toBe($statusBefore)
        ->and($reservation->segments()->pluck('status')->unique()->all())->toBe([ReservationSegmentStatus::Expired])
        ->and(settlementAlerts())->toBe([$case]);
    Queue::assertNotPushed(IssueReservationTicketsJob::class);
})->with(['no_seat', 'departure_closed', 'reservation_cancelled']);

it('leaves a ticketed trip untouched when a second payment succeeds or fails', function (string $status, array $alerts): void {
    $reservation = safetyReservation(safetyWorld());
    $first = safetyPayment($reservation);
    $second = safetyPayment($reservation);
    kkiapayKnows([
        'tx-1' => kkiapaySuccess($first),
        'tx-2' => kkiapaySuccess($second, ['status' => $status]),
    ]);

    kkiapayWebhook($first, 'tx-1');
    issueSafetyTickets($reservation);
    kkiapayWebhook($second, 'tx-2')->assertJsonPath('status', 'failed')->assertJsonPath('reservation_status', 'ticketed');

    expect($reservation->segments()->sole()->status)->toBe(ReservationSegmentStatus::Ticketed)
        ->and($first->fresh()->status)->toBe(PaymentStatus::Confirmed)
        ->and(settlementAlerts())->toBe($alerts);
})->with([
    'success' => ['SUCCESS', ['already_paid']],
    'failure' => ['FAILED', []],
]);

it('alerts when the same payment is collected twice', function (): void {
    $payment = safetyPayment(safetyReservation(safetyWorld()));
    kkiapayKnows(['tx-1' => kkiapaySuccess($payment), 'tx-2' => kkiapaySuccess($payment)]);

    kkiapayWebhook($payment, 'tx-1');
    kkiapayWebhook($payment, 'tx-1');
    expect(settlementAlerts())->toBe([]);

    kkiapayWebhook($payment, 'tx-2')->assertJsonPath('status', 'confirmed');
    expect(settlementAlerts())->toBe(['duplicate_transaction'])
        ->and($payment->fresh()->provider_transaction_id)->toBe('tx-1');
});

it('alerts when a paid reservation could not be ticketed', function (): void {
    $reservation = safetyReservation(safetyWorld(), ['1A'], ReservationStatus::Paid);
    $reservation->update(['ticket_issuance_status' => TicketIssuanceStatus::Failed]);

    (new IssueReservationTicketsJob($reservation->id))->failed(new RuntimeException('boom'));

    expect(settlementAlerts())->toBe(['issuance_failed']);
});

it('alerts when a paid reservation has no passenger to ticket', function (): void {
    $reservation = safetyReservation(safetyWorld(), [], ReservationStatus::Paid);

    issueSafetyTickets($reservation);

    expect(settlementAlerts())->toBe(['issuance_failed']);
});
