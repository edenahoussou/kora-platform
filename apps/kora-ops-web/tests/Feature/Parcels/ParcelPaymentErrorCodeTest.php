<?php

use App\Modules\Parcels\Models\Parcel;
use App\Modules\Payments\Contracts\PaymentProvider;
use App\Modules\Payments\Contracts\ProviderResponse;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Payments\Providers\FedaPayAdapter;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    $settings = app(IntegrationsSettings::class);
    $settings->fedapayEnabled = true;
    $settings->fedapaySecretKey = 'test-fedapay-key';
    $settings->save();

    app()->instance(FedaPayAdapter::class, new StubFedaPayProvider);
    app()->forgetInstance(PaymentManager::class);
});

/** Provider inerte : aucun appel réseau, la tentative reste en attente. */
final class StubFedaPayProvider implements PaymentProvider
{
    public function initiate(Payment $payment, array $payload = []): ProviderResponse
    {
        return new ProviderResponse(
            status: PaymentStatus::Pending,
            providerReference: 'FEDA-REF-'.$payment->id,
            providerTransactionId: 'FEDA-TX-'.$payment->id,
        );
    }

    public function verify(Payment $payment): ProviderResponse
    {
        return new ProviderResponse(status: PaymentStatus::Pending);
    }

    public function verifyWebhook(Request $request): ?array
    {
        return null;
    }

    public function supports(string $method, string $provider): bool
    {
        return $provider === 'fedapay';
    }

    public function name(): string
    {
        return 'fedapay';
    }
}

/** @return array{0: Parcel, 1: array<string, mixed>} */
function awaitingPaymentParcel($test): array
{
    $scenario = apiParcelScenario();
    Sanctum::actingAs($scenario['sender']);
    $uuid = $test->postJson('/api/v1/parcels', apiParcelPayload($scenario['corridor']))
        ->assertCreated()->json('data.uuid');
    $test->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/'.$uuid.'/inspect', ['weight_grams' => 5000, 'category' => 'allowed'])
        ->assertOk();

    return [Parcel::query()->where('uuid', $uuid)->firstOrFail(), $scenario];
}

/** @return array<string, mixed> */
function paymentAttemptPayload(array $overrides = []): array
{
    return $overrides + [
        'idempotency_key' => (string) Str::uuid(),
        'method' => 'mobile_money',
        'provider' => 'fedapay',
        'mobile_money_network' => 'mtn_momo',
        'amount' => 1500,
    ];
}

it('answers a machine-readable code on every 409 instead of a message only', function (): void {
    [$parcel] = awaitingPaymentParcel($this);

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload(['amount' => 1200]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'amount_must_match_quote')
        ->assertJsonPath('message', __('parcels.amount_must_match_quote'));

    $key = (string) Str::uuid();
    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload([
        'idempotency_key' => $key,
    ]))->assertSuccessful();

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload([
        'idempotency_key' => $key,
        'amount' => 1400,
    ]))->assertStatus(409)->assertJsonPath('error.code', 'payment_key_reused');

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload())
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'payment_in_progress');
});

it('exposes the pending attempt on the parcel so the app can resume it', function (): void {
    [$parcel] = awaitingPaymentParcel($this);

    $this->getJson("/api/v1/parcels/{$parcel->uuid}")
        ->assertOk()
        ->assertJsonPath('data.active_payment', null);

    $paymentUuid = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload())
        ->assertSuccessful()
        ->json('data.uuid');

    $response = $this->getJson("/api/v1/parcels/{$parcel->uuid}")->assertOk();

    expect($response->json('data.active_payment.uuid'))->toBe($paymentUuid)
        ->and($response->json('data.active_payment.status'))->toBe('pending')
        ->and($response->json('data.active_payment.provider'))->toBe('fedapay')
        ->and($response->json('data.active_payment.expires_at'))->not->toBeNull();
});

it('drops the resume pointer once the attempt is no longer pending', function (): void {
    [$parcel] = awaitingPaymentParcel($this);

    $paymentUuid = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", paymentAttemptPayload())
        ->assertSuccessful()
        ->json('data.uuid');

    Payment::query()->where('uuid', $paymentUuid)->update([
        'status' => PaymentStatus::Failed,
        'failure_code' => 'payment_declined',
    ]);

    $this->getJson("/api/v1/parcels/{$parcel->uuid}")
        ->assertOk()
        ->assertJsonPath('data.active_payment', null);
});
