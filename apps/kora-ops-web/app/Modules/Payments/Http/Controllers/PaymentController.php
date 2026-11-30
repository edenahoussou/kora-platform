<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Parcels\Services\ParcelPayments;
use App\Modules\Payments\Actions\ApplyProviderResponseAction;
use App\Modules\Payments\Actions\CancelPaymentAction;
use App\Modules\Payments\Actions\ConfirmPaymentAction;
use App\Modules\Payments\Actions\InitiatePaymentAction;
use App\Modules\Payments\Actions\VerifyPaymentAction;
use App\Modules\Payments\Http\Requests\InitiatePaymentRequest;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Wallet\Actions\ReconcileWalletTopUpAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * @group Payments
 *
 * Payment lifecycle endpoints: initiation, polling status, and provider webhook confirmation.
 */
class PaymentController extends Controller
{
    /** Stripe events that can move a KORA card payment forward. */
    private const STRIPE_WEBHOOK_EVENTS = [
        'checkout.session.completed',
        'checkout.session.expired',
        'payment_intent.payment_failed',
    ];

    /**
     * Initiate a payment for a held reservation.
     *
     * Requires a Sanctum bearer token.
     *
     * @authenticated
     *
     * @bodyParam reservation_uuid string required UUID of the held reservation.
     * @bodyParam method string required Payment method: `mobile_money` or `wallet`. Wallet is currently disabled.
     * @bodyParam provider string Provider from the server catalog: `fedapay` or `mtn_momo`. Required for `mobile_money`.
     * @bodyParam idempotency_key string required Client-generated key, scoped to the reservation and request payload.
     * @bodyParam phone string Mobile Money phone number. Required for `mobile_money`.
     * @bodyParam mobile_money_network string Mobile Money network supported by the selected provider.
     * @bodyParam wallet_amount integer Amount allocated to Wallet. Reserved for the disabled Wallet contract.
     * @bodyParam mobile_money_amount integer Amount allocated to Mobile Money. Must equal the server quote total in this iteration.
     *
     * @response 201 scenario="Payment initiated" {
     *   "data": {
     *     "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *     "status": "pending",
     *     "amount": 12500,
     *     "currency": "XOF",
     *     "method": "mobile_money",
     *     "provider": "mtn_momo",
     *     "provider_currency": "EUR",
     *     "provider_amount": 12500,
     *     "provider_reference": "MM-98270341",
     *     "provider_transaction_id": null,
     *     "mobile_money_network": "mtn_momo",
     *     "payer_phone": "+2290197421860",
     *     "confirmed_at": null,
     *     "last_verified_at": null,
     *     "next_action": "verify",
     *     "expires_at": "2026-08-20T08:15:00Z",
     *     "polling_interval_seconds": 10
     *   }
     * }
     */
    public function initiate(
        InitiatePaymentRequest $request,
        InitiatePaymentAction $initiatePayment,
    ): JsonResponse {
        $data = $request->paymentData();

        $reservation = Reservation::query()->where('uuid', $data['reservation_uuid'])->firstOrFail();

        $result = $initiatePayment->handle(
            reservation: $reservation,
            user: $request->user(),
            method: $data['method'],
            provider: $data['provider'],
            idempotencyKey: $data['idempotency_key'],
            phone: $data['phone'],
            mobileMoneyNetwork: $data['mobile_money_network'],
            walletAmount: $data['wallet_amount'],
            pointsAmount: $data['points_amount'],
            mobileMoneyAmount: $data['mobile_money_amount'],
        );

        $statusCode = $result['is_replay'] ? 200 : 201;

        return (new PaymentResource($result['payment']))
            ->response()
            ->setStatusCode($statusCode);
    }

    /**
     * List available payment methods and providers.
     *
     * Returns the catalog of payment methods and providers configured for the mobile app.
     *
     * Requires a Sanctum bearer token.
     *
     * @authenticated
     *
     * @response 200 scenario="Payment methods" {
     *   "data": {
     *     "country": "BJ",
     *     "currency": "XOF",
     *     "methods": [
     *       {
     *         "code": "mobile_money",
     *         "label": "Mobile Money",
     *         "enabled": true,
     *         "providers": [
     *           {
     *             "code": "mtn_momo",
     *             "label": "MTN MoMo",
     *             "enabled": true,
     *             "networks": ["mtn_momo"],
     *             "requires": ["phone", "mobile_money_network"],
     *             "interaction": "push",
     *             "polling_interval_seconds": 10,
     *             "verification": "server_verify"
     *           }
     *         ]
     *       },
     *       {
     *         "code": "wallet",
     *         "label": "Wallet KORA BUS",
     *         "enabled": false,
     *         "availability": "disabled_until_wallet_ledger",
     *         "providers": [],
     *         "requires": ["wallet_amount"]
     *       }
     *     ]
     *   }
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     */
    public function methods(PaymentManager $manager): JsonResponse
    {
        return response()->json(['data' => $manager->catalog()]);
    }

    /**
     * Explicitly verify a pending payment with its provider.
     *
     * Polls the payment provider for the current status and updates the payment record.
     *
     * @authenticated
     *
     * @response 200 scenario="Payment verified" {
     *   "data": {
     *     "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *     "status": "confirmed",
     *     "amount": 12500,
     *     "currency": "XOF",
     *     "method": "mobile_money",
     *     "provider": "mtn_momo",
     *     "provider_reference": "MM-98270341",
     *     "provider_transaction_id": null,
     *     "provider_currency": null,
     *     "provider_amount": null,
     *     "mobile_money_network": "mtn",
     *     "payer_phone": "+22901000000",
     *     "confirmed_at": "2026-08-20T08:05:00+00:00",
     *     "last_verified_at": "2026-08-20T08:06:00+00:00",
     *     "next_action": "wait_for_tickets",
     *     "expires_at": "2026-08-20T08:15:00+00:00",
     *     "polling_interval_seconds": 10
     *   }
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 404 scenario="Payment not found" {
     *   "message": "No query results for model [App\\Modules\\Payments\\Models\\Payment]."
     * }
     * @response 429 scenario="Too many verification attempts" {
     *   "message": "Too many requests. Please try again later."
     * }
     */
    public function verify(Payment $payment, Request $request, VerifyPaymentAction $verifyPayment): JsonResponse
    {
        $validated = $request->validate([
            'transaction_id' => ['nullable', 'string', 'max:64'],
        ]);

        $updatedPayment = $verifyPayment->handle($payment, $request->user(), $validated['transaction_id'] ?? null);

        return (new PaymentResource($updatedPayment))
            ->response()
            ->setStatusCode(200);
    }

    /**
     * Cancel a pending payment.
     *
     * @authenticated
     *
     * @response 200 scenario="Payment cancelled" {
     *   "data": {
     *     "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *     "status": "cancelled",
     *     "amount": 12500,
     *     "currency": "XOF",
     *     "method": "mobile_money",
     *     "provider": "mtn_momo",
     *     "provider_reference": "MM-98270341",
     *     "provider_transaction_id": null,
     *     "provider_currency": null,
     *     "provider_amount": null,
     *     "mobile_money_network": "mtn",
     *     "payer_phone": "+22901000000",
     *     "confirmed_at": null,
     *     "last_verified_at": null,
     *     "next_action": "retry",
     *     "expires_at": "2026-08-20T08:15:00+00:00",
     *     "polling_interval_seconds": 10
     *   }
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 404 scenario="Payment not found" {
     *   "message": "No query results for model [App\\Modules\\Payments\\Models\\Payment]."
     * }
     */
    public function cancel(Payment $payment, Request $request, CancelPaymentAction $cancelPayment): JsonResponse
    {
        $updatedPayment = $cancelPayment->handle($payment, $request->user());

        return (new PaymentResource($updatedPayment))
            ->response()
            ->setStatusCode(200);
    }

    /**
     * Get payment status (polling).
     *
     * Requires a Sanctum bearer token.
     *
     * @authenticated
     *
     * @response 200 scenario="Payment status" {
     *   "data": {
     *     "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *     "status": "confirmed",
     *     "amount": 12500,
     *     "currency": "XOF",
     *     "provider": "mtn_momo",
     *     "provider_reference": "MM-98270341",
     *     "confirmed_at": "2026-08-20T08:05:00Z",
     *     "reservation": {
     *       "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *       "status": "paid",
     *       "departure_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e"
     *     }
     *   }
     * }
     */
    public function show(Payment $payment, Request $request): JsonResponse
    {
        Gate::authorize('view', $payment);

        return (new PaymentResource($payment->loadMissing(['reservation.segments.departure'])))
            ->response()
            ->setStatusCode(200);
    }

    /**
     * Provider webhook / callback to confirm or fail a payment.
     *
     * Verifies the webhook signature via the provider adapter, then updates the payment
     * and reservation status. In local/testing environments, manual confirmation is
     * allowed without a real provider.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Payment confirmed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 403 scenario="Invalid webhook signature" {
     *   "error": "Invalid webhook signature."
     * }
     * @response 404 scenario="Payment not found" {
     *   "message": "No query results for model [App\\Modules\\Payments\\Models\\Payment]."
     * }
     */
    public function confirm(
        Request $request,
        Payment $payment,
        ConfirmPaymentAction $confirmPayment,
        PaymentManager $manager,
    ): JsonResponse {
        $provider = $payment->provider;

        // Verify webhook signature via the provider adapter.
        if ($manager->supports($provider)) {
            $adapter = $manager->resolve($provider);
            $verifiedPayload = $adapter->verifyWebhook($request);

            if ($verifiedPayload === null) {
                return response()->json(['error' => 'Invalid webhook signature.'], 403);
            }

            $transactionId = $this->transactionIdFromPayload($provider, $verifiedPayload);

            $updatedPayment = match (true) {
                $payment->parcel_charge_id !== null => app(ParcelPayments::class)->verify($payment, $transactionId, $verifiedPayload),
                $payment->reservation_id === null => app(ReconcileWalletTopUpAction::class)->verify($payment, $transactionId, $verifiedPayload),
                default => app(ApplyProviderResponseAction::class)->handle(
                    $payment,
                    $adapter->verify($this->verificationCandidate($payment, $provider, $transactionId)),
                    $verifiedPayload,
                    $transactionId,
                ),
            };

            return response()->json([
                'status' => $updatedPayment->status->value,
                'payment_uuid' => $updatedPayment->uuid,
                'reservation_uuid' => $updatedPayment->reservation?->uuid,
                'reservation_status' => $updatedPayment->reservation?->status->value,
            ]);
        }

        // Fallback for manual/test confirmations (no real provider).
        abort_unless($payment->reservation_id !== null && app()->environment(['local', 'testing']), 403, 'Manual payment confirmation is disabled outside local and testing environments.');

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:success,confirmed,failed'],
            'provider_reference' => ['nullable', 'string', 'max:255'],
            'provider_payload' => ['nullable', 'array'],
        ]);

        $updatedPayment = $confirmPayment->handle(
            payment: $payment,
            status: $validated['status'],
            providerReference: $validated['provider_reference'] ?? null,
            providerPayload: $validated['provider_payload'] ?? [],
        );

        return response()->json([
            'status' => $updatedPayment->status->value,
            'payment_uuid' => $updatedPayment->uuid,
            'reservation_uuid' => $updatedPayment->reservation?->uuid,
            'reservation_status' => $updatedPayment->reservation?->status->value,
        ]);
    }

    /**
     * FedaPay webhook endpoint.
     *
     * Receives payment status notifications from FedaPay. Verifies the webhook
     * signature and confirms or fails the corresponding payment.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Webhook processed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 400 scenario="Payment reference not found" {
     *   "error": "Payment reference not found in webhook."
     * }
     * @response 403 scenario="Invalid webhook signature" {
     *   "error": "Invalid webhook signature."
     * }
     * @response 404 scenario="Payment not found" {
     *   "error": "Payment not found."
     * }
     */
    public function webhookFedaPay(
        Request $request,
        PaymentManager $manager,
    ): JsonResponse {
        return $this->processProviderWebhook($request, $manager, 'fedapay');
    }

    /**
     * MTN MoMo webhook endpoint.
     *
     * Receives payment status notifications from MTN Mobile Money. Verifies the
     * webhook signature and confirms or fails the corresponding payment.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Webhook processed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 400 scenario="Payment reference not found" {
     *   "error": "Payment reference not found in webhook."
     * }
     * @response 403 scenario="Invalid webhook signature" {
     *   "error": "Invalid webhook signature."
     * }
     * @response 404 scenario="Payment not found" {
     *   "error": "Payment not found."
     * }
     */
    public function webhookMtnMomo(
        Request $request,
        PaymentManager $manager,
    ): JsonResponse {
        return $this->processProviderWebhook($request, $manager, 'mtn_momo');
    }

    /**
     * KKiaPay webhook endpoint.
     *
     * Receives transaction notifications from KKiaPay. The x-kkiapay-secret
     * header is checked against the hash configured on the merchant dashboard,
     * then the real status is verified server-side via the KKiaPay API.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Webhook processed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 400 scenario="Payment reference not found" {
     *   "error": "Payment reference not found in webhook."
     * }
     * @response 403 scenario="Invalid webhook signature" {
     *   "error": "Invalid webhook signature."
     * }
     * @response 404 scenario="Payment not found" {
     *   "error": "Payment not found."
     * }
     */
    public function webhookKkiapay(
        Request $request,
        PaymentManager $manager,
    ): JsonResponse {
        return $this->processProviderWebhook($request, $manager, 'kkiapay');
    }

    /**
     * Stripe webhook endpoint.
     *
     * Stripe Checkout is the only card confirmation signal. The signature is
     * verified with Stripe-Signature, then the checkout session is re-read
     * server-side: the event body is never trusted as a status source.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Payment confirmed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 200 scenario="Unrelated event ignored" {
     *   "status": "ignored"
     * }
     * @response 400 scenario="Payment reference not found in webhook" {
     *   "error": "Payment reference not found in webhook."
     * }
     * @response 403 scenario="Invalid webhook signature" {
     *   "error": "Invalid webhook signature."
     * }
     * @response 404 scenario="Payment not found" {
     *   "error": "Payment not found."
     * }
     */
    public function webhookStripe(
        Request $request,
        PaymentManager $manager,
    ): JsonResponse {
        return $this->processProviderWebhook($request, $manager, 'stripe');
    }

    /**
     * Process a provider webhook by verifying the signature and confirming the payment.
     */
    private function processProviderWebhook(
        Request $request,
        PaymentManager $manager,
        string $providerKey,
    ): JsonResponse {
        $adapter = $manager->resolve($providerKey);
        $verifiedPayload = $adapter->verifyWebhook($request);

        if ($verifiedPayload === null) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        if ($providerKey === 'stripe') {
            // Stripe fans out many event types on the same endpoint. Only the
            // checkout lifecycle changes a KORA payment, and branch transfers
            // are irrelevant here: acknowledge them so Stripe stops retrying.
            $event = (string) ($verifiedPayload['event'] ?? '');
            if (! in_array($event, self::STRIPE_WEBHOOK_EVENTS, true)) {
                return response()->json(['status' => 'ignored', 'event' => $event]);
            }
        }

        if ($providerKey === 'fedapay') {
            $verifiedPayload = $verifiedPayload['entity'] ?? data_get($verifiedPayload, 'data.object') ?? $verifiedPayload;
        }

        $paymentUuid = $verifiedPayload['custom_metadata']['kora_payment_uuid']
            ?? $verifiedPayload['externalId']
            ?? $verifiedPayload['partnerId']
            ?? null;

        if ($paymentUuid instanceof \Stringable) {
            $paymentUuid = (string) $paymentUuid;
        }

        $referenceId = $verifiedPayload['referenceId'] ?? null;
        if ($referenceId instanceof \Stringable) {
            $referenceId = (string) $referenceId;
        }

        $paymentUuid = is_string($paymentUuid) && $paymentUuid !== '' ? $paymentUuid : null;
        $referenceId = is_string($referenceId) && $referenceId !== '' ? $referenceId : null;

        if ($paymentUuid === null && $referenceId === null) {
            return response()->json(['error' => 'Payment reference not found in webhook.'], 400);
        }

        $payment = null;
        if ($paymentUuid !== null && Str::isUuid($paymentUuid)) {
            $payment = Payment::query()->where('provider', $providerKey)->where('uuid', $paymentUuid)->first();
        }

        if ($payment === null && $referenceId !== null) {
            $payment = Payment::query()
                ->where('provider', $providerKey)
                ->where('provider_reference', $referenceId)
                ->first();
        }

        if ($payment === null) {
            return response()->json(['error' => 'Payment not found.'], 404);
        }

        $transactionId = $this->transactionIdFromPayload($providerKey, $verifiedPayload);

        if ($payment->parcel_charge_id !== null) {
            $updatedPayment = app(ParcelPayments::class)->verify($payment, $transactionId, $verifiedPayload);
        } elseif ($payment->reservation_id === null) {
            $updatedPayment = app(ReconcileWalletTopUpAction::class)->verify($payment, $transactionId, $verifiedPayload);
        } else {
            $updatedPayment = app(ApplyProviderResponseAction::class)->handle(
                $payment,
                $adapter->verify($this->verificationCandidate($payment, $providerKey, $transactionId)),
                $verifiedPayload,
                $transactionId,
            );
        }

        return response()->json([
            'status' => $updatedPayment->status->value,
            'payment_uuid' => $updatedPayment->uuid,
            'reservation_uuid' => $updatedPayment->reservation?->uuid,
            'reservation_status' => $updatedPayment->reservation?->status->value,
        ]);
    }

    /**
     * FedaPay callback endpoint.
     *
     * Fedapay redirects/posts the transaction result to this URL after
     * processing. The transaction is then verified via the FedaPay API
     * (server-side) to confirm the real status — the callback itself is
     * not trusted as a source of truth.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Callback processed" {
     *   "status": "confirmed",
     *   "payment_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb80",
     *   "reservation_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *   "reservation_status": "paid"
     * }
     * @response 400 scenario="No transaction reference" {
     *   "error": "No transaction reference found in callback."
     * }
     * @response 404 scenario="Payment not found" {
     *   "error": "Payment not found."
     * }
     */
    public function callbackFedaPay(
        Request $request,
        PaymentManager $manager,
        ConfirmPaymentAction $confirmPayment,
    ): JsonResponse {
        // Fedapay may send the reference as a query param (redirect) or
        // in the JSON body (POST). We accept both.
        $reference = $request->query('reference')
            ?? $request->input('reference')
            ?? $request->input('transaction.reference')
            ?? null;

        $transactionId = $request->query('id')
            ?? $request->input('id')
            ?? $request->input('transaction.id')
            ?? null;

        $reference = is_string($reference) && strlen($reference) <= 255 ? $reference : null;
        $transactionId = is_scalar($transactionId) && strlen((string) $transactionId) <= 128 ? (string) $transactionId : null;

        if ($reference === null && $transactionId === null) {
            return response()->json(['error' => 'No transaction reference found in callback.'], 400);
        }

        // Find the payment by provider_reference or provider_transaction_id.
        $payment = null;
        if ($reference !== null) {
            $payment = Payment::query()->where('provider', 'fedapay')->where('provider_reference', $reference)->first();
        }
        if ($payment === null && $transactionId !== null) {
            $payment = Payment::query()->where('provider', 'fedapay')->where('provider_transaction_id', $transactionId)->first();
        }

        if ($payment === null) {
            return response()->json(['error' => 'Payment not found.'], 404);
        }

        // Always verify the real status via the FedaPay API.
        $adapter = $manager->resolve($payment->provider);
        $updatedPayment = match (true) {
            $payment->parcel_charge_id !== null => app(ParcelPayments::class)->verify($payment, $transactionId),
            $payment->reservation_id === null => app(ReconcileWalletTopUpAction::class)->verify($payment, $transactionId),
            default => app(ApplyProviderResponseAction::class)->handle(
                $payment,
                $adapter->verify($this->verificationCandidate($payment, $payment->provider, $transactionId)),
                [],
                $transactionId,
            ),
        };

        return response()->json([
            'status' => $updatedPayment->status->value,
            'payment_uuid' => $updatedPayment->uuid,
            'reservation_uuid' => $updatedPayment->reservation?->uuid,
            'reservation_status' => $updatedPayment->reservation?->status->value,
        ]);
    }

    /**
     * Adapter verification must query the transaction ID proven by the
     * authenticated webhook, without mutating the persisted payment row.
     */
    private function verificationCandidate(Payment $payment, string $providerKey, ?string $transactionId): Payment
    {
        if ($transactionId === null || ! in_array($providerKey, ['kkiapay', 'fedapay', 'stripe'], true)) {
            return $payment;
        }

        $candidate = clone $payment;
        $candidate->provider_transaction_id = $transactionId;

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function transactionIdFromPayload(string $providerKey, array $payload): ?string
    {
        $transactionId = match ($providerKey) {
            'kkiapay' => $payload['transactionId'] ?? null,
            'fedapay' => $payload['id'] ?? null,
            'mtn_momo' => $payload['financialTransactionId'] ?? null,
            // Only a checkout session id identifies the Stripe object KORA
            // stores. A payment_intent id is not a session: passing it to
            // Session::retrieve() would only produce a verification error.
            'stripe' => data_get($payload, 'data.object') === 'checkout.session'
                ? data_get($payload, 'data.id')
                : null,
            default => null,
        };

        return is_scalar($transactionId) && strlen((string) $transactionId) <= 128
            ? (string) $transactionId
            : null;
    }
}
