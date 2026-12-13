<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Booking\Http\Requests\StorePassengersRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Données voyageurs d'une réservation de vente convoyeur (MEZ-196). Mêmes
 * règles de saisie que le guichet (StorePassengersRequest) ; l'accès est
 * garanti par OnboardSaleGuard (convoyeur affecté + réservation du départ).
 */
class OnboardSalePassengersRequest extends StorePassengersRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * StorePassengersRequest sert le guichet web : son failedValidation
     * redirige vers une route Inertia. Ici on est sur /api/v1 : le mobile
     * attend un 422 JSON standard.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw (new ValidationException($validator))
            ->errorBag($this->errorBag)
            ->redirectTo($this->getRedirectUrl());
    }
}
