<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Rapprochement d'une déclaration Mobile Money faite à bord (MEZ-197) :
 * la direction marque la déclaration vérifiée (fonds arrivés) ou rejetée
 * (anomalie à traiter). Acte indépendant du reversement espèces.
 */
class VerifyOnboardMomoRequest extends FormRequest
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
            'decision' => ['required', Rule::in([
                OnboardMomoVerificationStatus::Verified->value,
                OnboardMomoVerificationStatus::Rejected->value,
            ])],
            'note' => ['required_if:decision,rejected', 'nullable', 'string', 'max:500'],
        ];
    }
}
