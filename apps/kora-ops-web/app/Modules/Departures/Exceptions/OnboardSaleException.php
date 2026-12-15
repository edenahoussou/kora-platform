<?php

namespace App\Modules\Departures\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Refus d'une opération de vente convoyeur (MEZ-196) depuis le terminal du
 * convoyeur. Se rend en JSON `{ error: { code, message } }` : le mobile
 * s'appuie sur le code, jamais sur le texte.
 */
class OnboardSaleException extends RuntimeException
{
    public const string NOT_ASSIGNED = 'not_assigned';

    public const string SALE_NOT_AUTHORIZED = 'sale_not_authorized';

    public const string DEPARTURE_NOT_SELLABLE = 'departure_not_sellable';

    public const string INVALID_SEGMENT = 'invalid_segment';

    public const string RESERVATION_NOT_ON_THIS_DEPARTURE = 'reservation_not_on_this_departure';

    public const string FEATURE_DISABLED = 'feature_disabled';

    private function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function notAssigned(): self
    {
        return new self(self::NOT_ASSIGNED, 'Ce départ ne vous est pas affecté.', 403);
    }

    /**
     * Depuis MEZ-197 (retour lead), la vente convoyeur n'est plus liée à une
     * affectation : elle exige la permission `onboard-sales.create`, portée
     * par le convoyeur et par les rôles d'agence. Ce refus remplace
     * `not_assigned` sur les routes de vente.
     */
    public static function saleNotAuthorized(): self
    {
        return new self(
            self::SALE_NOT_AUTHORIZED,
            'Votre compte n’est pas autorisé à vendre des billets depuis un terminal.',
            403,
        );
    }

    public static function departureNotSellable(): self
    {
        return new self(
            self::DEPARTURE_NOT_SELLABLE,
            'Ce départ n’est plus vendable : il est arrivé, annulé, ou l’heure limite de vente est dépassée.',
            422,
        );
    }

    public static function invalidSegment(string $message): self
    {
        return new self(self::INVALID_SEGMENT, $message, 422);
    }

    public static function reservationNotOnThisDeparture(): self
    {
        return new self(
            self::RESERVATION_NOT_ON_THIS_DEPARTURE,
            'Cette réservation n\'appartient pas à une vente convoyeur de ce départ.',
            404,
        );
    }

    public static function featureDisabled(): self
    {
        return new self(
            self::FEATURE_DISABLED,
            'La vente convoyeur n\'est pas activée.',
            404,
        );
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'error' => ['code' => $this->errorCode, 'message' => $this->getMessage()],
        ], $this->status);
    }
}
