<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Confirmation d'une remise d'espèces par l'une des deux parties.
 *
 * Le côté (convoyeur ou agence) n'est jamais un paramètre : il est déduit
 * de l'identité de l'appelant. Le montant est facultatif — s'il est fourni
 * et qu'il diffère du montant déclaré, la confirmation est refusée pour
 * forcer un signalement d'écart plutôt qu'une validation approximative.
 */
class ConfirmOnboardRemittanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['sometimes', 'integer', 'min:1'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.integer' => 'Le montant confirmé doit être un entier.',
            'amount.min' => 'Le montant confirmé doit être strictement positif.',
            'note.max' => 'La note ne peut pas dépasser 255 caractères.',
        ];
    }
}
