<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Rapprochement en masse de déclarations Mobile Money faites à bord
 * (MEZ-197) : même décision pour un lot de créances.
 */
class BulkVerifyOnboardMomoRequest extends FormRequest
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
            'receivable_uuids' => ['required', 'array', 'min:1', 'max:100'],
            'receivable_uuids.*' => ['required', 'uuid', 'distinct'],
            'decision' => ['required', Rule::in([
                OnboardMomoVerificationStatus::Verified->value,
                OnboardMomoVerificationStatus::Rejected->value,
            ])],
            'note' => ['required_if:decision,rejected', 'nullable', 'string', 'max:500'],
        ];
    }
}
