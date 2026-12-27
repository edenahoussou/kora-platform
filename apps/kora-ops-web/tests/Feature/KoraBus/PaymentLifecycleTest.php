<?php

use App\Models\User;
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
use App\Modules\Payments\Actions\ConfirmPaymentAction;
use App\Modules\Payments\Contracts\PaymentProvider;
use App\Modules\Payments\Contracts\ProviderResponse;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Payments\Providers\Fake\FakePaymentProvider;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Settings\Settings\OperationsSettings;
use App\Modules\Ticketing\Data\TicketIssuanceStatus;
use App\Modules\Ticketing\Jobs\IssueReservationTicketsJob;
use App\Modules\Ticketing\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    // Bind a fake payment manager that returns the fake provider for all keys.
    $this->app->bind(PaymentManager::class, function (): PaymentManager {
        $manager = new PaymentManager;

        // Override resolve to always return the fake provider.
        $reflection = new ReflectionClass($manager);
        $property = $reflection->getProperty('resolved');
        $property->setValue($manager, [
            'fedapay' => new FakePaymentProvider,
            'mtn_momo' => new FakePaymentProvider,
            'fake' => new FakePaymentProvider,
        ]);

        return $manager;
    });

    FakePaymentProvider::reset();
});

it('requires authentication to initiate and poll payments', function (): void {
    $this->postJson('/api/v1/payments/initiate', [])->assertUnauthorized();
    $this->getJson('/api/v1/payments/'.Str::uuid())->assertUnauthorized();
    $this->getJson('/api/v1/payments/methods')->assertUnauthorized();
});

it('exposes the configured mobile payment catalog without credentials', function (): void {
    $settings = app(IntegrationsSettings::class);
    $settings->fedapayEnabled = true;
    $settings->fedapaySecretKey = 'test-fedapay-key';
    $settings->mtnMomoEnabled = true;
    $settings->mtnMomoSubscriptionKey = 'test-subscription';
    $settings->mtnMomoUserId = 'test-user';
    $settings->mtnMomoApiKey = 'test-api-key';
    $settings->save();

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/payments/methods')
        ->assertOk()
        ->assertJsonPath('data.country', 'BJ')
        ->assertJsonPath('data.currency', 'XOF')
        ->assertJsonPath('data.methods.0.code', 'mobile_money')
        ->assertJsonPath('data.methods.0.providers.0.verification', 'server_verify')
        ->assertJsonPath('data.methods.2.code', 'wallet')
        ->assertJsonPath('data.methods.2.enabled', true)
        ->assertJsonPath('data.methods.2.availability', 'points_only')
        ->assertJsonMissingPath('data.methods.0.providers.0.api_key');
});

it('uses EUR only as the MTN sandbox protocol currency without applying an FX rate', function (): void {
    $manager = app(PaymentManager::class);

    expect($manager->providerCurrency('mtn_momo'))->toBe('EUR')
        ->and($manager->providerAmount('mtn_momo', 15000, 'XOF'))->toBe([
            'amount' => 15000,
            'currency' => 'EUR',
        ]);

    // Le manager lit l'environnement MTN dans IntegrationsSettings.
    $settings = app(IntegrationsSettings::class);
    $settings->mtnMomoEnvironment = 'production';
    $settings->save();

    expect($manager->providerCurrency('mtn_momo'))->toBe('XOF')
        ->and($manager->providerAmount('mtn_momo', 15000, 'XOF'))->toBe([
            'amount' => 15000,
            'currency' => 'XOF',
        ]);
});

it('initiates payment for held reservation', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $idempotencyKey = (string) Str::uuid();

    $response = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.amount', 15000)
        ->assertJsonPath('data.currency', 'XOF')
        ->assertJsonPath('data.provider', 'mtn_momo')
        ->assertJsonPath('data.polling_interval_seconds', 10);

    expect($response->json('data.provider_reference'))->not->toBeNull();

    $this->assertDatabaseHas('payments', [
        'reservation_id' => $scenario['reservation']->id,
        'idempotency_key' => $idempotencyKey,
        'status' => 'pending',
    ]);
});

it('is idempotent on payment initiation with same idempotency key', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $idempotencyKey = (string) Str::uuid();

    $firstRes = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ])->assertCreated()->json();

    $secondRes = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ])->assertOk()->json();

    expect($secondRes['data']['uuid'])->toBe($firstRes['data']['uuid']);
    expect(Payment::query()->where('idempotency_key', $idempotencyKey)->count())->toBe(1);
});

it('rejects reusing a payment idempotency key with a different payload', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $idempotencyKey = (string) Str::uuid();
    $payload = [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ];

    $this->postJson('/api/v1/payments/initiate', $payload)->assertCreated();

    $this->postJson('/api/v1/payments/initiate', [
        ...$payload,
        'provider' => 'fedapay',
    ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
});

it('does not replay a legacy payment without a request fingerprint', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);
    $idempotencyKey = (string) Str::uuid();

    Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
});

it('does not replay a payment idempotency key across reservations', function (): void {
    $scenario = paymentTestScenario();
    $otherReservation = Reservation::create([
        'created_by_user_id' => $scenario['user']->id,
        'status' => ReservationStatus::Held,
        'total_amount' => 15000,
        'currency' => 'XOF',
        'channel' => 'mobile',
        'expires_at' => now()->addMinutes(15),
    ]);
    Sanctum::actingAs($scenario['user']);

    $idempotencyKey = (string) Str::uuid();
    $payload = [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => $idempotencyKey,
    ];

    $this->postJson('/api/v1/payments/initiate', $payload)->assertCreated();
    FakePaymentProvider::$nextReference = 'FAKE-REF-456';

    $second = $this->postJson('/api/v1/payments/initiate', [
        ...$payload,
        'reservation_uuid' => $otherReservation->uuid,
    ])->assertCreated();

    expect($second->json('data.reservation.uuid'))->toBe($otherReservation->uuid)
        ->and(Payment::query()->where('idempotency_key', $idempotencyKey)->count())->toBe(2);
});

it('rejects unsupported mobile payment providers before creating a payment', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'stripe',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertJsonValidationErrors(['provider']);
});

it('keeps the wallet in the catalog and rejects wallet cash initiation until activation', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $this->getJson('/api/v1/payments/methods')
        ->assertOk()
        ->assertJsonPath('data.methods.2.code', 'wallet')
        ->assertJsonPath('data.methods.2.enabled', true)
        ->assertJsonPath('data.methods.2.availability', 'points_only');

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'wallet',
        'wallet_amount' => 15000,
        'idempotency_key' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertJsonValidationErrors(['wallet_amount']);
});

it('rejects initiation for expired reservation', function (): void {
    $scenario = paymentTestScenario();
    $scenario['reservation']->update(['expires_at' => now()->subMinute()]);
    Sanctum::actingAs($scenario['user']);

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['reservation_uuid']);
});

it('forbids initiating payment on another user reservation', function (): void {
    $scenario = paymentTestScenario();
    $otherUser = User::factory()->create();
    Sanctum::actingAs($otherUser);

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertForbidden();
});

it('polls payment status and includes reservation status', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-TEST1234',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    $response = $this->getJson("/api/v1/payments/{$payment->uuid}");

    $response->assertOk()
        ->assertJsonPath('data.uuid', $payment->uuid)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.amount', 15000)
        ->assertJsonPath('data.currency', 'XOF')
        ->assertJsonPath('data.provider_reference', 'MM-TEST1234')
        ->assertJsonPath('data.reservation.uuid', $scenario['reservation']->uuid)
        ->assertJsonPath('data.reservation.status', 'held')
        ->assertJsonPath('data.reservation.departure_uuid', $scenario['departure']->uuid);
});

it('explicitly verifies a pending payment through the provider adapter', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-VERIFY1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;

    $this->postJson("/api/v1/payments/{$payment->uuid}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.next_action', 'wait_for_tickets');

    expect($payment->fresh()->last_verified_at)->not->toBeNull();
});

it('preserves a callback confirmation that lands before the 202 response', function (): void {
    Queue::fake([IssueReservationTicketsJob::class]);
    $scenario = paymentTestScenario();
    $passenger = ReservationPassenger::create([
        'reservation_id' => $scenario['reservation']->id,
        'first_name' => 'Rachida',
        'last_name' => 'BIO',
        'phone' => '+2290197421861',
        'nationality' => 'BJ',
    ]);
    $scenario['segment']->update(['reservation_passenger_id' => $passenger->id]);

    $manager = new PaymentManager;
    $property = (new ReflectionClass($manager))->getProperty('resolved');
    $property->setValue($manager, [
        'mtn_momo' => new CallbackBefore202Provider,
        'fake' => new FakePaymentProvider,
    ]);
    $this->app->instance(PaymentManager::class, $manager);

    Sanctum::actingAs($scenario['user']);
    $payload = [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421861',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ];

    $this->postJson('/api/v1/payments/initiate', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', 'confirmed');

    $payment = Payment::query()->sole();

    expect($payment->status)->toBe(PaymentStatus::Confirmed)
        ->and($payment->provider_reference)->toBe('MM-RACE-202')
        ->and($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Paid);

    Queue::assertPushed(IssueReservationTicketsJob::class, 1);

    $this->postJson('/api/v1/payments/initiate', $payload)
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    Queue::assertPushed(IssueReservationTicketsJob::class, 1);
});

it('issues one ticket per passenger asynchronously after payment confirmation', function (): void {
    Queue::fake([IssueReservationTicketsJob::class]);
    $settings = app(OperationsSettings::class);
    $settings->fill([
        'parcelPassengerBaggageAllowanceGrams' => 28_000,
        'parcelPassengerBaggageExcessPerKgFcfa' => 175,
    ])->save();

    $scenario = paymentTestScenario();
    $passenger = ReservationPassenger::create([
        'reservation_id' => $scenario['reservation']->id,
        'first_name' => 'Aïcha',
        'last_name' => 'HOUNKPÈ',
        'phone' => '+2290197421860',
        'nationality' => 'BJ',
    ]);
    $scenario['segment']->update(['reservation_passenger_id' => $passenger->id]);

    config(['analytics.enabled' => true, 'analytics.environment' => 'staging', 'analytics.project' => 'staging', 'analytics.region' => 'eu', 'analytics.key' => 'local-test']);
    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-TICKET1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;

    $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'success',
        'provider_reference' => 'MM-TICKET1',
    ])->assertOk();

    $settings->fill([
        'parcelPassengerBaggageAllowanceGrams' => 30_000,
        'parcelPassengerBaggageExcessPerKgFcfa' => 200,
    ])->save();
    Queue::assertPushed(IssueReservationTicketsJob::class, 1);
    app()->call([new IssueReservationTicketsJob($scenario['reservation']->id), 'handle']);

    $ticket = Ticket::query()->where('reservation_id', $scenario['reservation']->id)->sole();
    expect($ticket->baggage_allowance_grams)->toBe(28000)
        ->and($ticket->baggage_excess_per_kg_fcfa)->toBe(175);

    expect($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Ticketed)
        ->and($scenario['reservation']->fresh()->ticket_issuance_status)->toBe(TicketIssuanceStatus::Issued)
        ->and(Ticket::query()->where('reservation_id', $scenario['reservation']->id)->count())->toBe(1);
    expect(DB::table('sales_metrics')->where('event', 'bus_ticket_issued')->count())->toBe(1);
    $payment->refresh()->update(['failure_code' => 'unresolved']);
    $this->artisan('analytics:reconcile', ['day' => now()->toDateString()])->expectsOutput('bus_ticket_issued=0')->assertSuccessful();
});

it('cancels a pending payment for its owner', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-CANCEL1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    $this->postJson("/api/v1/payments/{$payment->uuid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('forbids polling payment of another user', function (): void {
    $scenario = paymentTestScenario();
    $otherUser = User::factory()->create();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-TEST1234',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    Sanctum::actingAs($otherUser);
    $this->getJson("/api/v1/payments/{$payment->uuid}")->assertForbidden();
});

it('confirms payment via webhook and updates reservation and segments to paid', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-WEBHOOK1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;

    $response = $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'success',
        'provider_reference' => 'MM-WEBHOOK1',
        'provider_payload' => ['transaction_id' => 'TRX-998877'],
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'confirmed')
        ->assertJsonPath('payment_uuid', $payment->uuid)
        ->assertJsonPath('reservation_uuid', $scenario['reservation']->uuid)
        ->assertJsonPath('reservation_status', 'paid');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Confirmed);
    expect($payment->fresh()->confirmed_at)->not->toBeNull();
    expect($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Paid);
    expect($scenario['segment']->fresh()->status)->toBe(ReservationSegmentStatus::Paid);
});

it('fails payment via webhook and releases segments/expires reservation', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-WEBHOOK2',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Failed;

    $response = $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'failed',
        'provider_reference' => 'MM-WEBHOOK2',
        'provider_payload' => ['error_code' => 'INSUFFICIENT_FUNDS'],
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('payment_uuid', $payment->uuid)
        ->assertJsonPath('reservation_uuid', $scenario['reservation']->uuid)
        ->assertJsonPath('reservation_status', 'expired');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Failed);
    expect($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Expired);
    expect($scenario['segment']->fresh()->status)->toBe(ReservationSegmentStatus::Expired);
    expect($scenario['segment']->fresh()->released_at)->not->toBeNull();
});

it('does not downgrade a terminal payment after a later webhook replay', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-REPLAY1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;
    $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'success',
        'provider_reference' => 'MM-REPLAY1',
    ])->assertOk();

    FakePaymentProvider::$nextStatus = PaymentStatus::Failed;
    $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'failed',
        'provider_reference' => 'MM-REPLAY1',
    ])->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Confirmed)
        ->and($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Paid);
});

it('hides numeric IDs in payment responses', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $initPayload = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertCreated()->json();

    $paymentUuid = $initPayload['data']['uuid'];

    $pollPayload = $this->getJson("/api/v1/payments/{$paymentUuid}")
        ->assertOk()->json();

    foreach ([$initPayload, $pollPayload] as $payload) {
        $flattened = Arr::dot($payload);
        foreach (array_keys($flattened) as $key) {
            expect($key)->not->toEndWith('.id')
                ->and($key)->not->toBe('id');
        }
    }
});

it('routes payment to the correct provider via PaymentManager', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $response = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'fedapay',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.provider', 'fedapay')
        ->assertJsonPath('data.status', 'pending');

    expect($response->json('data.provider_reference'))->not->toBeNull();
});

it('rejects webhook with invalid signature for supported provider', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'fedapay',
        'provider_reference' => 'FEDA-123',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    // Override the fake to return null (invalid signature).
    FakePaymentProvider::$webhookValid = false;

    $response = $this->postJson("/api/v1/payments/{$payment->uuid}/confirm", [
        'status' => 'success',
    ]);

    $response->assertForbidden()
        ->assertJsonPath('error', 'Invalid webhook signature.');
});

it('handles FedaPay webhook via dedicated endpoint', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'fedapay',
        'provider_reference' => 'FEDA-WH1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;
    FakePaymentProvider::$webhookPayload = [
        'custom_metadata' => ['kora_payment_uuid' => $payment->uuid],
        'status' => 'approved',
    ];

    $response = $this->postJson('/api/v1/payments/webhook/fedapay', [
        'custom_metadata' => ['kora_payment_uuid' => $payment->uuid],
        'status' => 'approved',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'confirmed')
        ->assertJsonPath('payment_uuid', $payment->uuid);
});

it('handles MTN MoMo webhook via dedicated endpoint', function (): void {
    $scenario = paymentTestScenario();

    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'provider' => 'mtn_momo',
        'provider_reference' => 'MM-WH1',
        'idempotency_key' => (string) Str::uuid(),
        'amount' => 15000,
        'currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ]);

    FakePaymentProvider::$nextStatus = PaymentStatus::Confirmed;
    FakePaymentProvider::$webhookPayload = [
        'externalId' => $payment->uuid,
        'status' => 'SUCCESSFUL',
    ];

    $response = $this->postJson('/api/v1/payments/webhook/mtn-momo', [
        'externalId' => $payment->uuid,
        'status' => 'SUCCESSFUL',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'confirmed')
        ->assertJsonPath('payment_uuid', $payment->uuid);
});

it('rejects webhook when payment reference not found in payload', function (): void {
    FakePaymentProvider::$webhookPayload = ['status' => 'approved'];

    $response = $this->postJson('/api/v1/payments/webhook/fedapay', [
        'status' => 'approved',
    ]);

    $response->assertStatus(400)
        ->assertJsonPath('error', 'Payment reference not found in webhook.');
});

it('rejects webhook for non-existent payment', function (): void {
    FakePaymentProvider::$webhookPayload = [
        'custom_metadata' => ['kora_payment_uuid' => Str::uuid()],
        'status' => 'approved',
    ];

    $response = $this->postJson('/api/v1/payments/webhook/fedapay', [
        'custom_metadata' => ['kora_payment_uuid' => Str::uuid()],
        'status' => 'approved',
    ]);

    $response->assertStatus(404)
        ->assertJsonPath('error', 'Payment not found.');
});

it('does not expose provider credentials in payment response', function (): void {
    $scenario = paymentTestScenario();
    Sanctum::actingAs($scenario['user']);

    $response = $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'mobile_money',
        'provider' => 'mtn_momo',
        'phone' => '+2290197421860',
        'mobile_money_network' => 'mtn_momo',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $response->assertCreated();

    $flattened = Arr::dot($response->json());
    foreach (array_keys($flattened) as $key) {
        expect($key)->not->toContain('api_key')
            ->and($key)->not->toContain('secret')
            ->and($key)->not->toContain('subscription_key')
            ->and($key)->not->toContain('password');
    }
});

/**
 * @return array<string, mixed>
 */
function paymentTestScenario(): array
{
    $user = User::factory()->create();

    $line = Line::query()->firstOrCreate(
        ['code' => 'PAY-L1'],
        [
            'name' => 'Cotonou - Parakou Payment',
            'countries_crossed' => ['BJ'],
            'distance_km' => 450,
            'estimated_duration_minutes' => 360,
            'status' => 'active',
        ],
    );

    $originPhysical = PhysicalStop::query()->firstOrCreate(
        ['name' => 'Origin PAY Physical'],
        ['city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active'],
    );
    $origin = Stop::query()->firstOrCreate(
        ['line_id' => $line->id, 'stop_order' => 1],
        ['physical_stop_id' => $originPhysical->id, 'name' => 'Origin PAY', 'city' => 'Cotonou', 'country' => 'BJ', 'km_from_origin' => 0, 'status' => 'active'],
    );
    $destinationPhysical = PhysicalStop::query()->firstOrCreate(
        ['name' => 'Dest PAY Physical'],
        ['city' => 'Parakou', 'country' => 'BJ', 'status' => 'active'],
    );
    $destination = Stop::query()->firstOrCreate(
        ['line_id' => $line->id, 'stop_order' => 2],
        ['physical_stop_id' => $destinationPhysical->id, 'name' => 'Dest PAY', 'city' => 'Parakou', 'country' => 'BJ', 'km_from_origin' => 450, 'status' => 'active'],
    );

    $bus = Bus::query()->firstOrCreate(
        ['registration_number' => 'PAY-BUS-001'],
        ['brand' => 'KORA', 'model' => 'Coach PAY', 'seat_count' => 1, 'status' => 'active'],
    );

    $seat1A = Seat::query()->firstOrCreate(
        ['bus_id' => $bus->id, 'code' => '1A'],
        ['type' => 'standard', 'sellable' => true, 'status' => 'active'],
    );

    $departure = Departure::query()->firstOrCreate(
        ['line_id' => $line->id, 'bus_id' => $bus->id, 'departure_date' => '2026-08-22', 'departure_time' => '07:00'],
        ['estimated_arrival_at' => CarbonImmutable::parse('2026-08-22 13:00'), 'status' => 'scheduled'],
    );

    $reservation = Reservation::create([
        'created_by_user_id' => $user->id,
        'status' => ReservationStatus::Held,
        'total_amount' => 15000,
        'currency' => 'XOF',
        'channel' => 'mobile',
        'expires_at' => now()->addMinutes(15),
    ]);

    $segment = ReservationSegment::create([
        'reservation_id' => $reservation->id,
        'departure_id' => $departure->id,
        'seat_id' => $seat1A->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'origin_stop_order' => $origin->stop_order,
        'destination_stop_order' => $destination->stop_order,
        'status' => ReservationSegmentStatus::Held,
    ]);

    return compact('user', 'line', 'origin', 'destination', 'bus', 'seat1A', 'departure', 'reservation', 'segment');
}

final class CallbackBefore202Provider implements PaymentProvider
{
    public function initiate(Payment $payment, array $payload = []): ProviderResponse
    {
        // Simulate MTN delivering its callback and the server confirming the
        // payment while requestToPay is still on the wire, before the 202.
        app(ConfirmPaymentAction::class)->handle(
            payment: $payment,
            status: 'confirmed',
            providerReference: 'MM-RACE-202',
            providerPayload: ['transaction_id' => 'RACE-TX'],
        );

        return new ProviderResponse(
            status: PaymentStatus::Pending,
            providerReference: 'MM-RACE-202',
            payload: ['status' => 'PENDING', 'late' => '202'],
            message: '202 arrived after the callback.',
        );
    }

    public function verify(Payment $payment): ProviderResponse
    {
        return new ProviderResponse(
            status: PaymentStatus::Confirmed,
            providerReference: 'MM-RACE-202',
            payload: ['status' => 'SUCCESSFUL'],
        );
    }

    public function verifyWebhook(Request $request): ?array
    {
        return null;
    }

    public function supports(string $method, string $provider): bool
    {
        return $provider === 'mtn_momo';
    }

    public function name(): string
    {
        return 'mtn_momo';
    }
}

it('reconciles one paid booking independently of payment attempts and tickets', function (): void {
    $scenario = paymentTestScenario();
    $day = now()->toDateString();
    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id,
        'method' => 'mobile_money', 'provider' => 'mtn_momo',
        'mobile_money_network' => 'mtn_momo', 'provider_reference' => 'MM-RECONCILE',
        'idempotency_key' => (string) Str::uuid(), 'amount' => 15000,
        'currency' => 'XOF', 'status' => PaymentStatus::Pending,
    ]);
    $this->artisan('analytics:reconcile', ['day' => $day])->expectsOutput('bus_booking_paid=0')->assertSuccessful();
    $payment->update(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now()]);
    $this->artisan('analytics:reconcile', ['day' => $day])
        ->expectsOutput('bus_booking_paid=1')->expectsOutput('bus_ticket_issued=0')->assertSuccessful();
    $this->artisan('analytics:reconcile', ['day' => now()->addDay()->toDateString()])
        ->expectsOutput('bus_booking_paid=0')->assertSuccessful();
    $this->artisan('analytics:reconcile', ['day' => '2026-02-31'])->assertFailed();
});

it('tracks a bus payment attempt separately from a failed payment and a paid reservation', function (): void {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging', 'analytics.project' => 'staging', 'analytics.region' => 'eu', 'analytics.key' => 'local-test']);
    $scenario = paymentTestScenario();
    $payment = Payment::create([
        'reservation_id' => $scenario['reservation']->id, 'method' => 'mobile_money', 'provider' => 'mtn_momo',
        'mobile_money_network' => 'mtn_momo', 'provider_reference' => 'MM-METRICS',
        'idempotency_key' => (string) Str::uuid(), 'amount' => 15000,
        'currency' => 'XOF', 'status' => PaymentStatus::Pending,
    ]);
    $payment->update(['status' => PaymentStatus::Failed]);
    $scenario['reservation']->update(['status' => ReservationStatus::Paid]);
    $scenario['reservation']->update(['status' => ReservationStatus::Ticketed]);
    expect(DB::table('sales_metrics')->where('event', 'bus_booking_paid')->count())->toBe(0);
    $payment->update(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now(), 'failure_code' => 'unresolved']);
    expect(DB::table('sales_metrics')->where('event', 'payment_confirmed')->count())->toBe(0);
    $payment->update(['failure_code' => null]);
    $events = DB::table('sales_metrics')->pluck('event')->sort()->values()->all();
    expect($events)->toBe(['bus_booking_paid', 'payment_attempted', 'payment_confirmed', 'payment_failed']);
});
