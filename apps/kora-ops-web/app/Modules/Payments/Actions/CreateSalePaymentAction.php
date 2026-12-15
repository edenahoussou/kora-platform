<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Booking\Services\SaleOrigin;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class CreateSalePaymentAction
{
    /** @param array<string,mixed> $attributes */
    public function execute(array $attributes): Payment
    {
        try {
            if (! isset($attributes['verified_by'])) {
                return Payment::query()->create($attributes);
            }
            $seller = User::query()->whereKey($attributes['verified_by'])->firstOrFail();

            return Payment::query()->create(SaleOrigin::payment($seller) + $attributes);
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->errorInfo[2] ?? '';
            if (! str_contains($message, 'payments_manual_momo_network_reference')
                && ! str_contains($message, 'payments_manual_mobile_reference_unique')
                && ! str_contains($message, 'payments.mobile_money_network, payments.provider_reference')
                && ! str_contains($message, 'payments.provider, payments.mobile_money_network, payments.agency_payment_account_id, payments.provider_reference')) {
                throw $exception;
            }
            throw ValidationException::withMessages(['provider_reference' => 'Cette référence Mobile Money a déjà été utilisée.']);
        }
    }
}
