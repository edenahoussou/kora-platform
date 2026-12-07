<?php

namespace App\Modules\Parcels\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Refus d'un paiement Colis côté client.
 *
 * Se rend en JSON `{ message, error: { code, message } }` : le client lit le
 * message, la machine lit le code. Le message de premier niveau reste exposé
 * pour ne rien casser chez les clients déjà branchés sur `abort(409)`.
 */
class ParcelPaymentException extends RuntimeException
{
    public const string PAYMENT_IN_PROGRESS = 'payment_in_progress';

    public const string QUOTE_NO_LONGER_COLLECTIBLE = 'quote_no_longer_collectible';

    public const string AMOUNT_MUST_MATCH_QUOTE = 'amount_must_match_quote';

    public const string PARCEL_NO_COLLECTIBLE_QUOTE = 'parcel_no_collectible_quote';

    public const string PAYMENT_KEY_REUSED = 'payment_key_reused';

    private function __construct(
        private readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function paymentInProgress(): self
    {
        return new self(self::PAYMENT_IN_PROGRESS, __('parcels.payment_in_progress'));
    }

    public static function quoteNoLongerCollectible(): self
    {
        return new self(self::QUOTE_NO_LONGER_COLLECTIBLE, __('parcels.quote_no_longer_collectible'));
    }

    public static function amountMustMatchQuote(): self
    {
        return new self(self::AMOUNT_MUST_MATCH_QUOTE, __('parcels.amount_must_match_quote'));
    }

    public static function parcelNoCollectibleQuote(): self
    {
        return new self(self::PARCEL_NO_COLLECTIBLE_QUOTE, __('parcels.parcel_no_collectible_quote'));
    }

    public static function paymentKeyReused(): self
    {
        return new self(self::PAYMENT_KEY_REUSED, __('parcels.payment_key_reused'));
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error' => ['code' => $this->errorCode, 'message' => $this->getMessage()],
        ], 409);
    }
}
