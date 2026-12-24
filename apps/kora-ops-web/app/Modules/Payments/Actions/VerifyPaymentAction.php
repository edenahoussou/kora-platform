<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Wallet\Actions\ReconcileWalletTopUpAction;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class VerifyPaymentAction
{
    public function __construct(
        private readonly PaymentManager $manager,
        private readonly ConfirmPaymentAction $confirmPayment,
    ) {}

    public function handle(Payment $payment, User $user, ?string $providerTransactionId = null): Payment
    {
        Gate::forUser($user)->authorize('view', $payment);

        if ($payment->reservation_id === null) {
            if ($payment->status->isTerminal() && $providerTransactionId === null) {
                return $payment;
            }

            return app(ReconcileWalletTopUpAction::class)->verify($payment, $payment->provider === 'kkiapay' ? $providerTransactionId : null);
        }

        // The KKiaPay widget lets the passenger try again after a failure: a new
        // transaction may then settle a payment KORA had already closed.
        $isRetry = $providerTransactionId !== null
            && $payment->provider === 'kkiapay'
            && in_array($payment->status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true);

        if ($payment->status->isTerminal() && ! $isRetry) {
            return $payment->fresh(['reservation.segments.departure']);
        }

        $candidate = $payment;
        if ($isRetry) {
            $candidate = clone $payment;
            $candidate->provider_transaction_id = $providerTransactionId;
        } elseif ($providerTransactionId !== null && $payment->provider === 'kkiapay') {
            if ($payment->provider_transaction_id === null) {
                $payment->update(['provider_transaction_id' => $providerTransactionId]);
            } elseif ($payment->provider_transaction_id !== $providerTransactionId) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Cette transaction ne correspond pas au paiement en cours.',
                ]);
            }
        }

        $response = $this->manager->resolve($payment->provider)->verify($candidate);
        $updated = $this->confirmPayment->handle(
            payment: $payment,
            status: $response->status->value,
            providerReference: $response->providerReference,
            providerPayload: $response->payload,
        );

        $updated->update(['last_verified_at' => now()]);

        return $updated->fresh(['reservation.segments.departure']);
    }
}
