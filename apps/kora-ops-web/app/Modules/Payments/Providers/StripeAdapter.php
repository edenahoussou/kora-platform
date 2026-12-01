<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Contracts\PaymentProvider;
use App\Modules\Payments\Contracts\ProviderResponse;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

/**
 * Stripe card provider adapter (hosted Checkout).
 *
 * Card payments are delegated to Stripe Checkout: initiate() returns a
 * `checkout_url` the client opens in a WebView, and 3DS/SCA is handled by
 * Stripe on its own page. This mirrors the FedaPay redirect pattern, so the
 * mobile app needs no native SDK.
 *
 * Webhooks are the only confirmation signal: the signature is verified with
 * the official SDK, and the authoritative status is always re-read from the
 * Checkout Session before the payment row is updated.
 *
 * @see https://docs.stripe.com/payments/checkout
 */
final class StripeAdapter implements PaymentProvider
{
    /**
     * Stripe expresses amounts in the currency minor unit. Currencies in this
     * list have no minor unit, so the KORA amount is sent unchanged. XOF is
     * zero-decimal: 5 000 FCFA is sent as 5000, not 500000.
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg',
        'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
    ];

    public function __construct(
        private readonly string $secretKey,
        private readonly ?string $webhookSecret,
        private readonly ?string $successUrl = null,
        private readonly ?string $cancelUrl = null,
    ) {}

    private function configure(): void
    {
        Stripe::setApiKey($this->secretKey);
    }

    /**
     * Convert a KORA amount into the Stripe minor unit for the currency.
     */
    private function minorUnitAmount(int $amount, string $currency): int
    {
        return in_array(strtolower($currency), self::ZERO_DECIMAL_CURRENCIES, true)
            ? $amount
            : $amount * 100;
    }

    /**
     * Convert a Stripe minor-unit amount back into a KORA amount.
     */
    private function majorUnitAmount(int|string|null $amount, string $currency): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        $value = (int) $amount;

        return in_array(strtolower($currency), self::ZERO_DECIMAL_CURRENCIES, true)
            ? $value
            : intdiv($value, 100);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, string>
     */
    private function cleanMetadata(Payment $payment, array $metadata = []): array
    {
        $values = array_merge([
            'kora_payment_uuid' => $payment->uuid,
            'kora_reservation_uuid' => $payment->reservation?->uuid,
            'kora_wallet_topup_uuid' => $payment->walletTopUp?->uuid,
            'kora_parcel_charge_uuid' => $payment->parcel_charge_id !== null ? $payment->parcelCharge?->uuid : null,
        ], $metadata);

        $cleaned = [];

        foreach ($values as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $cleaned[(string) $key] = (string) $value;
            }
        }

        return $cleaned;
    }

    private function successUrl(Payment $payment): string
    {
        $configured = $this->successUrl;

        if (filled($configured)) {
            return $configured.(str_contains($configured, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}';
        }

        return rtrim((string) config('app.url'), '/').'/paiement/carte/retour?payment='.$payment->uuid.'&session_id={CHECKOUT_SESSION_ID}';
    }

    private function cancelUrl(Payment $payment): string
    {
        if (filled($this->cancelUrl)) {
            return $this->cancelUrl;
        }

        return rtrim((string) config('app.url'), '/').'/paiement/carte/annule?payment='.$payment->uuid;
    }

    public function initiate(Payment $payment, array $payload = []): ProviderResponse
    {
        if (blank($this->secretKey)) {
            return new ProviderResponse(
                status: PaymentStatus::Failed,
                payload: ['initiation_issue' => 'provider_unavailable'],
                message: 'Stripe n’est pas configuré.',
            );
        }

        $currency = strtoupper((string) ($payment->provider_currency ?? $payment->currency));
        $amount = (int) ($payment->provider_amount ?? $payment->amount);

        if ($amount <= 0) {
            return new ProviderResponse(
                status: PaymentStatus::Failed,
                payload: ['initiation_issue' => 'invalid_payment_details'],
            );
        }

        try {
            $this->configure();

            $metadata = $this->cleanMetadata($payment, [
                'kora_amount' => (string) $amount,
                'kora_currency' => $currency,
            ]);

            $params = [
                'mode' => 'payment',
                'client_reference_id' => $payment->uuid,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($currency),
                        'unit_amount' => $this->minorUnitAmount($amount, $currency),
                        'product_data' => [
                            'name' => Str::limit($payment->providerDescription(), 120, ''),
                        ],
                    ],
                ]],
                'metadata' => $metadata,
                'payment_intent_data' => ['metadata' => $metadata],
                'success_url' => $this->successUrl($payment),
                'cancel_url' => $this->cancelUrl($payment),
            ];

            $email = $payload['customer_email'] ?? null;
            if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $params['customer_email'] = $email;
            }

            /** @var Session $session */
            $session = Session::create($params, ['idempotency_key' => 'kora-'.$payment->uuid]);

            $url = (string) ($session->url ?? '');
            if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw new UnexpectedValueException('Stripe checkout URL missing or invalid.');
            }

            return new ProviderResponse(
                status: PaymentStatus::Pending,
                providerReference: (string) $session->id,
                payload: ['checkout_url' => $url],
                message: 'Ouvrez la page de paiement Stripe pour finaliser le règlement par carte.',
                providerTransactionId: (string) $session->id,
            );
        } catch (Throwable $e) {
            $httpStatus = $e instanceof ApiErrorException ? $e->getHttpStatus() : null;
            $issue = in_array($httpStatus, [400, 402, 422], true) ? 'invalid_payment_details' : 'provider_unavailable';

            Log::warning('Stripe initiation failed', [
                'payment_uuid' => $payment->uuid,
                'exception' => $e::class,
                'http_status' => $httpStatus,
            ]);

            return new ProviderResponse(
                status: PaymentStatus::Failed,
                payload: ['initiation_issue' => $issue],
                message: 'Impossible de démarrer le paiement Stripe.',
            );
        }
    }

    public function verify(Payment $payment): ProviderResponse
    {
        $sessionId = $payment->provider_transaction_id ?? $payment->provider_reference;

        if (blank($sessionId)) {
            return new ProviderResponse(
                status: PaymentStatus::Pending,
                message: 'Aucune session Stripe à vérifier.',
            );
        }

        try {
            $this->configure();

            /** @var Session $session */
            $session = Session::retrieve((string) $sessionId);

            return new ProviderResponse(
                status: $this->mapSessionStatus($session),
                providerReference: (string) $session->id,
                providerTransactionId: (string) $session->id,
                payload: $this->normalizedPayload($session),
                message: 'Stripe status: '.((string) ($session->status ?? 'unknown')),
            );
        } catch (Throwable $e) {
            Log::error('Stripe verify failed', [
                'payment_uuid' => $payment->uuid,
                'exception' => $e::class,
            ]);

            return new ProviderResponse(
                status: PaymentStatus::Pending,
                payload: ['verification_issue' => 'provider_unavailable'],
                message: 'Failed to query Stripe checkout session.',
            );
        }
    }

    private function mapSessionStatus(Session $session): PaymentStatus
    {
        $paymentStatus = (string) ($session->payment_status ?? '');
        $status = (string) ($session->status ?? '');

        return match (true) {
            $paymentStatus === 'paid' => PaymentStatus::Confirmed,
            $status === 'expired' => PaymentStatus::Cancelled,
            $status === 'complete' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };
    }

    /**
     * Flatten the Checkout Session into the KORA-normalized payload used by
     * the business flow guards (correlation UUID, amount, currency, receipt).
     *
     * @return array<string, mixed>
     */
    private function normalizedPayload(Session $session): array
    {
        /** @var array<string, mixed> $data */
        $data = $session->toArray();
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $paymentUuid = $data['client_reference_id'] ?? ($metadata['kora_payment_uuid'] ?? null);

        return [
            'id' => $data['id'] ?? null,
            'status' => $data['status'] ?? null,
            'payment_status' => $data['payment_status'] ?? null,
            'payment_intent' => $data['payment_intent'] ?? null,
            'amount' => $this->majorUnitAmount($data['amount_total'] ?? null, $currency),
            'currency' => $currency,
            'metadata' => $metadata,
            'custom_metadata' => array_filter([
                'kora_payment_uuid' => $paymentUuid,
                'kora_reservation_uuid' => $metadata['kora_reservation_uuid'] ?? null,
                'kora_wallet_topup_uuid' => $metadata['kora_wallet_topup_uuid'] ?? null,
            ], static fn (mixed $value): bool => is_string($value) && $value !== ''),
            'session' => $data,
        ];
    }

    public function verifyWebhook(Request $request): ?array
    {
        $body = $request->getContent();
        $signature = $request->header('Stripe-Signature');

        if ($signature === null) {
            Log::warning('Stripe webhook missing signature header');

            return null;
        }

        if (blank($this->webhookSecret)) {
            Log::warning('Stripe webhook secret not configured');

            return null;
        }

        try {
            $event = Webhook::constructEvent($body, $signature, (string) $this->webhookSecret);
        } catch (Throwable $e) {
            Log::warning('Stripe webhook signature mismatch', [
                'exception' => $e::class,
            ]);

            return null;
        }

        $object = $event->data->object;
        /** @var array<string, mixed> $data */
        $data = $object->toArray();
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $paymentUuid = $data['client_reference_id'] ?? ($metadata['kora_payment_uuid'] ?? null);

        return [
            'event' => (string) $event->type,
            'id' => $data['id'] ?? null,
            'referenceId' => $data['id'] ?? null,
            'custom_metadata' => array_filter([
                'kora_payment_uuid' => $paymentUuid,
            ], static fn (mixed $value): bool => is_string($value) && $value !== ''),
            'data' => $data,
        ];
    }

    public function supports(string $method, string $provider): bool
    {
        return $provider === 'stripe' && $method === 'card';
    }

    public function name(): string
    {
        return 'stripe';
    }
}
