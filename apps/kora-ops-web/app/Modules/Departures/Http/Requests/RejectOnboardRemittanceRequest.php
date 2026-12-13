<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Rejet d'une remise contestée (montant reçu différent, espèces non
 * parvenues…). Le motif est obligatoire : c'est lui qui permet de rouvrir
 * le dossier sans perdre la trace du désaccord.
 */
class RejectOnboardRemittanceRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Indiquez le motif du rejet.',
            'reason.max' => 'Le motif ne peut pas dépasser 255 caractères.',
        ];
    }
}
