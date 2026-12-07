<?php

use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Services\ParcelPayments;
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
});

/**
 * Provider FedaPay pilotable : renvoie le statut terminal demandé, avec un
 * payload FedaPay réaliste (métadonnées, devise, montant).
 */
final class ScriptedFedaPayProvider implements PaymentProvider
{
    public ?string $nextStatus = 'declined';

    public bool $breakCorrelation = false;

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
        return new ProviderResponse(
            status: match ($this->nextStatus) {
                'approved' => PaymentStatus::Confirmed,
                'pending' => PaymentStatus::Pending,
                default => PaymentStatus::Failed,
            },
            providerReference: $payment->provider_reference ?? 'FEDA-REF-'.$payment->id,
            providerTransactionId: $payment->provider_transaction_id ?? 'FEDA-TX-'.$payment->id,
            payload: [
                'status' => $this->nextStatus,
                'custom_metadata' => [
                    'kora_payment_uuid' => $this->breakCorrelation ? (string) Str::uuid() : $payment->uuid,
                ],
                'currency' => ['iso' => $payment->provider_currency],
                'amount' => (string) $payment->provider_amount,
            ],
            message: 'FedaPay status: '.$this->nextStatus,
        );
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

/**
 * Colis pesé, prêt à payer depuis l’application passager.
 *
 * @return array{0: Parcel, 1: ScriptedFedaPayProvider}
 */
function payableParcelWithFedaPay($test): array
{
    $scenario = apiParcelScenario();
    Sanctum::actingAs($scenario['sender']);
    $uuid = $test->postJson('/api/v1/parcels', apiParcelPayload($scenario['corridor']))
        ->assertCreated()->json('data.uuid');
    $test->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/'.$uuid.'/inspect', ['weight_grams' => 5000, 'category' => 'allowed'])
        ->assertOk();

    $provider = new ScriptedFedaPayProvider;
    app()->instance(FedaPayAdapter::class, $provider);
    app()->forgetInstance(PaymentManager::class);

    return [Parcel::query()->where('uuid', $uuid)->firstOrFail(), $provider];
}

/** @return array<string, mixed> */
function mobileMoneyPaymentPayload(): array
{
    return [
        'idempotency_key' => (string) Str::uuid(),
        'method' => 'mobile_money',
        'provider' => 'fedapay',
        'mobile_money_network' => 'mtn_momo',
        'amount' => 1500,
    ];
}

it('exposes the provider decline to the client instead of leaving the payment pending', function (): void {
    [$parcel, $provider] = payableParcelWithFedaPay($this);

    $paymentUuid = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", mobileMoneyPaymentPayload())
        ->assertSuccessful()
        ->assertJsonPath('data.status', 'pending')
        ->json('data.uuid');

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments/{$paymentUuid}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.failure.code', 'payment_declined')
        ->assertJsonPath('data.next_action', 'retry');

    $payment = Payment::query()->where('uuid', $paymentUuid)->sole();

    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->failure_code)->toBe('payment_declined')
        ->and($payment->failure_message)->not->toBeNull();
});

it('reports a terminal failure even when the provider metadata no longer matches', function (): void {
    [$parcel, $provider] = payableParcelWithFedaPay($this);
    $provider->breakCorrelation = true;

    $paymentUuid = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", mobileMoneyPaymentPayload())
        ->assertSuccessful()
        ->json('data.uuid');

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments/{$paymentUuid}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.failure.code', 'payment_declined');
});

it('lets the sender retry once the previous attempt has failed', function (): void {
    [$parcel, $provider] = payableParcelWithFedaPay($this);

    $first = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", mobileMoneyPaymentPayload())
        ->assertSuccessful()->json('data.uuid');

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments/{$first}/verify")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed');

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", mobileMoneyPaymentPayload())
        ->assertSuccessful()
        ->assertJsonPath('data.status', 'pending');
});

it('stamps an explicit timeout reason when an attempt expires without a provider answer', function (): void {
    [$parcel, $provider] = payableParcelWithFedaPay($this);
    $provider->nextStatus = 'pending';

    $paymentUuid = $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", mobileMoneyPaymentPayload())
        ->assertSuccessful()->json('data.uuid');

    Payment::query()->where('uuid', $paymentUuid)->update(['created_at' => now()->subHour()]);
    app(ParcelPayments::class)->expirePending();

    $payment = Payment::query()->where('uuid', $paymentUuid)->sole();

    expect($payment->status)->toBe(PaymentStatus::Cancelled)
        ->and($payment->failure_code)->toBe('payment_timeout')
        ->and($payment->failure_message)->not->toBeNull();
});
