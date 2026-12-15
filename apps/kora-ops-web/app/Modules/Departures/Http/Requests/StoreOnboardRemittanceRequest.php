<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reversement d'espèces de la vente convoyeur (MEZ-197).
 *
 * Deux formes exclusives : nominative (un convoyeur reverse ce qu'il a
 * encaissé) ou par agence (une agence reverse la caisse commune de ses
 * convoyeurs vendeurs). Remise partielle ou globale : l'affectation aux
 * créances est FIFO côté serveur.
 */
class StoreOnboardRemittanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('onboard-receivables.manage') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'conductor_uuid' => ['required', 'uuid', 'exists:users,uuid'],
            'agency_uuid' => ['prohibited'],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
