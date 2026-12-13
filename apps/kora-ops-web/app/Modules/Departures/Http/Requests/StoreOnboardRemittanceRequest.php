<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
            'conductor_uuid' => ['required_without:agency_uuid', 'nullable', 'uuid', 'exists:users,uuid'],
            'agency_uuid' => ['required_without:conductor_uuid', 'nullable', 'uuid', 'exists:agencies,uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Un reversement vise exactement un porteur : jamais les deux, jamais
     * aucun.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('conductor_uuid') && $this->filled('agency_uuid')) {
                $validator->errors()->add(
                    'agency_uuid',
                    'Indiquez soit un convoyeur, soit une agence, pas les deux.',
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'conductor_uuid.required_without' => 'Indiquez le convoyeur ou l’agence qui reverse.',
            'agency_uuid.required_without' => 'Indiquez le convoyeur ou l’agence qui reverse.',
        ];
    }
}
