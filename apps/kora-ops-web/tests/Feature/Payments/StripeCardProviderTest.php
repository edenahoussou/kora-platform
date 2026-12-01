<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Payments\Providers\StripeAdapter;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

beforeEach(function (): void {
    ApiRequestor::setHttpClient(new FakeStripeHttpClient);

    $settings = app(IntegrationsSettings::class);
    $settings->fedapayEnabled = false;
    $settings->mtnMomoEnabled = false;
    $settings->kkiapayEnabled = false;
    $settings->stripeEnabled = true;
    $settings->stripePublishableKey = 'pk_test_kora';
    $settings->stripeSecretKey = 'sk_test_kora';
    $settings->stripeWebhookSecret = 'whsec_kora_test';
    $settings->stripeEnvironment = 'test';
    $settings->stripeSuccessUrl = 'https://app.koraexpress.app/paiement/retour';
    $settings->stripeCancelUrl = 'https://app.koraexpress.app/paiement/annule';
    $settings->save();
});

afterEach(function (): void {
    ApiRequestor::setHttpClient(null);
});

it('creates a hosted checkout session and exposes its URL', function (): void {
    $client = stripeClient();
    $payment = stripePayment();
    $client->queueJson(stripeSessionPayload($payment->uuid, [
        'id' => 'cs_test_abc',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_abc',
    ]));

    $response = app(StripeAdapter::class)->initiate($payment, ['method' => 'card']);

    expect($response->status)->toBe(PaymentStatus::Pending)
        ->and($response->payload['checkout_url'])->toBe('https://checkout.stripe.com/c/pay/cs_test_abc')
        ->and($response->providerReference)->toBe('cs_test_abc')
        ->and($response->providerTransactionId)->toBe('cs_test_abc');

    $request = $client->requests[0];
    expect($request['url'])->toEndWith('/v1/checkout/sessions')
        // XOF is zero-decimal: 15 000 FCFA is sent as 15000, never 1500000.
        ->and($request['params']['line_items'][0]['price_data']['unit_amount'])->toBe(15000)
        ->and($request['params']['line_items'][0]['price_data']['currency'])->toBe('xof')
        ->and($request['params']['client_reference_id'])->toBe($payment->uuid)
        ->and($request['params']['mode'])->toBe('payment');
});

it('fails initiation when the secret key is missing', function (): void {
    $payment = stripePayment();

    $adapter = new StripeAdapter(
        secretKey: '',
        webhookSecret: null,
    );

    $response = $adapter->initiate($payment, ['method' => 'card']);

    expect($response->status)->toBe(PaymentStatus::Failed)
        ->and($response->payload['initiation_issue'])->toBe('provider_unavailable');
});

it('maps the session status to the KORA payment status', function (string $sessionStatus, ?string $paymentStatus, int $amountTotal, PaymentStatus $expected): void {
    $client = stripeClient();
    $payment = stripePayment(['provider_reference' => 'cs_test_map', 'provider_transaction_id' => 'cs_test_map']);

    $client->queueJson(stripeSessionPayload($payment->uuid, [
        'id' => 'cs_test_map',
        'status' => $sessionStatus,
        'payment_status' => $paymentStatus,
        'amount_total' => $amountTotal,
    ]));

    $response = app(StripeAdapter::class)->verify($payment);

    expect($response->status)->toBe($expected)
        ->and($response->payload['currency'])->toBe('XOF')
        ->and($response->payload['custom_metadata']['kora_payment_uuid'])->toBe($payment->uuid);
})->with([
    'paid session confirmed' => ['complete', 'paid', 15000, PaymentStatus::Confirmed],
    'open session still pending' => ['open', 'unpaid', 15000, PaymentStatus::Pending],
    'expired session cancelled' => ['expired', 'unpaid', 15000, PaymentStatus::Cancelled],
    'completed but unpaid failed' => ['complete', 'unpaid', 15000, PaymentStatus::Failed],
]);

it('accepts a signed stripe webhook and confirms the reservation from the session', function (): void {
    $client = stripeClient();
    $scenario = stripeScenario();
    Sanctum::actingAs($scenario['user']);

    $payment = stripeReservationPayment($scenario['reservation'], ['provider_transaction_id' => 'cs_test_hook', 'provider_reference' => 'cs_test_hook']);

    $client->queueJson(stripeSessionPayload($payment->uuid, [
        'id' => 'cs_test_hook',
        'status' => 'complete',
        'payment_status' => 'paid',
    ]));

    $payload = stripeEvent('checkout.session.completed', stripeSessionPayload($payment->uuid, [
        'id' => 'cs_test_hook',
        'status' => 'complete',
        'payment_status' => 'paid',
    ]));

    $this->call(
        'POST',
        '/api/v1/payments/webhook/stripe',
        [],
        [],
        [],
        stripeHeaders($payload),
        json_encode($payload, JSON_THROW_ON_ERROR),
    )->assertOk()->assertJsonPath('status', 'confirmed');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Confirmed)
        ->and($scenario['reservation']->fresh()->status)->toBe(ReservationStatus::Paid);
});

it('rejects a stripe webhook with an invalid signature', function (): void {
    stripeClient();
    $scenario = stripeScenario();
    $payment = stripeReservationPayment($scenario['reservation'], ['provider_transaction_id' => 'cs_test_bad']);

    $payload = stripeEvent('checkout.session.completed', stripeSessionPayload($payment->uuid, ['id' => 'cs_test_bad']));

    $this->call(
        'POST',
        '/api/v1/payments/webhook/stripe',
        [],
        [],
        [],
        ['HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=deadbeef', 'CONTENT_TYPE' => 'application/json'],
        json_encode($payload, JSON_THROW_ON_ERROR),
    )->assertForbidden();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('acknowledges unrelated stripe events without touching payments', function (): void {
    stripeClient();
    $payload = stripeEvent('customer.created', ['id' => 'cus_test', 'object' => 'customer']);

    $this->call(
        'POST',
        '/api/v1/payments/webhook/stripe',
        [],
        [],
        [],
        stripeHeaders($payload),
        json_encode($payload, JSON_THROW_ON_ERROR),
    )->assertOk()->assertJsonPath('status', 'ignored');
});

it('exposes stripe as the only card provider in the catalog', function (): void {
    $settings = app(IntegrationsSettings::class);
    $settings->kkiapayEnabled = true;
    $settings->kkiapayPublicKey = 'kpk-test';
    $settings->kkiapayPrivateKey = 'ksk-test';
    $settings->kkiapaySecretKey = 'ksek-test';
    $settings->save();

    Sanctum::actingAs(User::factory()->create());

    $response = $this->getJson('/api/v1/payments/methods')->assertOk();

    $card = collect($response->json('data.methods'))->firstWhere('code', 'card');

    expect($card['enabled'])->toBeTrue()
        ->and(array_column($card['providers'], 'code'))->toBe(['stripe']);
});

it('disables the card method until Stripe is configured in OPS', function (): void {
    $settings = app(IntegrationsSettings::class);
    $settings->stripeEnabled = false;
    $settings->stripeSecretKey = null;
    $settings->save();

    Sanctum::actingAs(User::factory()->create());

    $response = $this->getJson('/api/v1/payments/methods')->assertOk();

    $card = collect($response->json('data.methods'))->firstWhere('code', 'card');

    expect($card['enabled'])->toBeFalse()
        ->and($card['providers'])->toBe([]);
});

it('rejects card payments routed to the legacy aggregators', function (string $provider): void {
    $scenario = stripeScenario();
    Sanctum::actingAs($scenario['user']);

    $this->postJson('/api/v1/payments/initiate', [
        'reservation_uuid' => $scenario['reservation']->uuid,
        'method' => 'card',
        'provider' => $provider,
        'idempotency_key' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertJsonValidationErrors('provider');
})->with(['kkiapay', 'fedapay']);

it('rejects card payments through the payment manager on legacy aggregators', function (string $provider): void {
    $manager = app(PaymentManager::class);

    expect(fn () => $manager->assertAvailable('card', $provider))
        ->toThrow(ValidationException::class);

    expect($manager->resolve('fedapay')->supports('card', 'fedapay'))->toBeFalse()
        ->and($manager->resolve('kkiapay')->supports('card', 'kkiapay'))->toBeFalse()
        ->and($manager->resolve('stripe')->supports('card', 'stripe'))->toBeTrue()
        ->and($manager->resolve('stripe')->supports('mobile_money', 'stripe'))->toBeFalse();
})->with(['kkiapay', 'fedapay']);

it('keeps mobile money untouched on the aggregators', function (): void {
    $manager = app(PaymentManager::class);

    expect($manager->resolve('fedapay')->supports('mobile_money', 'fedapay'))->toBeTrue()
        ->and($manager->resolve('kkiapay')->supports('mobile_money', 'kkiapay'))->toBeTrue();
});

function stripeClient(): FakeStripeHttpClient
{
    $client = new FakeStripeHttpClient;
    ApiRequestor::setHttpClient($client);

    return $client;
}

function stripePayment(array $attributes = []): Payment
{
    return new Payment(array_merge([
        'uuid' => (string) Str::uuid(),
        'method' => 'card',
        'provider' => 'stripe',
        'amount' => 15000,
        'currency' => 'XOF',
        'provider_amount' => 15000,
        'provider_currency' => 'XOF',
        'status' => PaymentStatus::Pending,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stripeSessionPayload(string $paymentUuid, array $overrides = []): array
{
    return array_merge([
        'id' => 'cs_test_session',
        'object' => 'checkout.session',
        'mode' => 'payment',
        'status' => 'open',
        'payment_status' => 'unpaid',
        'amount_total' => 15000,
        'currency' => 'xof',
        'client_reference_id' => $paymentUuid,
        'metadata' => ['kora_payment_uuid' => $paymentUuid],
        'url' => 'https://checkout.stripe.com/c/pay/'.$paymentUuid,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function stripeEvent(string $type, array $object): array
{
    return [
        'id' => 'evt_test_'.Str::lower(Str::random(12)),
        'object' => 'event',
        'api_version' => '2026-01-01',
        'created' => time(),
        'type' => $type,
        'data' => ['object' => $object],
    ];
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, string>
 */
function stripeHeaders(array $payload): array
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_kora_test');

    return [
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        'CONTENT_TYPE' => 'application/json',
    ];
}

function stripeReservationPayment(Reservation $reservation, array $attributes = []): Payment
{
    return Payment::create(array_merge([
        'reservation_id' => $reservation->id,
        'method' => 'card',
        'provider' => 'stripe',
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', 'stripe-test'),
        'amount' => $reservation->total_amount,
        'currency' => $reservation->currency,
        'provider_amount' => $reservation->total_amount,
        'provider_currency' => $reservation->currency,
        'status' => PaymentStatus::Pending,
    ], $attributes));
}

/**
 * @return array<string, mixed>
 */
function stripeScenario(): array
{
    $user = User::factory()->create();

    $line = Line::query()->firstOrCreate(
        ['code' => 'STR-L1'],
        [
            'name' => 'Cotonou - Parakou Stripe',
            'countries_crossed' => ['BJ'],
            'distance_km' => 450,
            'estimated_duration_minutes' => 360,
            'status' => 'active',
        ],
    );

    $originPhysical = PhysicalStop::query()->firstOrCreate(
        ['name' => 'Origin STR Physical'],
        ['city' => 'Cotonou', 'country' => 'BJ', 'status' => 'active'],
    );
    $origin = Stop::query()->firstOrCreate(
        ['line_id' => $line->id, 'stop_order' => 1],
        ['physical_stop_id' => $originPhysical->id, 'name' => 'Origin STR', 'city' => 'Cotonou', 'country' => 'BJ', 'km_from_origin' => 0, 'status' => 'active'],
    );
    $destinationPhysical = PhysicalStop::query()->firstOrCreate(
        ['name' => 'Dest STR Physical'],
        ['city' => 'Parakou', 'country' => 'BJ', 'status' => 'active'],
    );
    $destination = Stop::query()->firstOrCreate(
        ['line_id' => $line->id, 'stop_order' => 2],
        ['physical_stop_id' => $destinationPhysical->id, 'name' => 'Dest STR', 'city' => 'Parakou', 'country' => 'BJ', 'km_from_origin' => 450, 'status' => 'active'],
    );

    $bus = Bus::query()->firstOrCreate(
        ['registration_number' => 'STR-BUS-001'],
        ['brand' => 'KORA', 'model' => 'Coach STR', 'seat_count' => 1, 'status' => 'active'],
    );

    $seat1A = Seat::query()->firstOrCreate(
        ['bus_id' => $bus->id, 'code' => '1A'],
        ['type' => 'standard', 'sellable' => true, 'status' => 'active'],
    );

    $departure = Departure::query()->firstOrCreate(
        ['line_id' => $line->id, 'bus_id' => $bus->id, 'departure_date' => '2026-08-23', 'departure_time' => '07:00'],
        ['estimated_arrival_at' => CarbonImmutable::parse('2026-08-23 13:00'), 'status' => 'scheduled'],
    );

    $reservation = Reservation::create([
        'created_by_user_id' => $user->id,
        'status' => ReservationStatus::Held,
        'total_amount' => 15000,
        'currency' => 'XOF',
        'channel' => 'mobile',
        'expires_at' => now()->addMinutes(15),
    ]);

    ReservationSegment::create([
        'reservation_id' => $reservation->id,
        'departure_id' => $departure->id,
        'seat_id' => $seat1A->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'origin_stop_order' => $origin->stop_order,
        'destination_stop_order' => $destination->stop_order,
        'status' => ReservationSegmentStatus::Held,
    ]);

    return compact('user', 'line', 'origin', 'destination', 'bus', 'seat1A', 'departure', 'reservation');
}
