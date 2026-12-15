<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Réception en masse de reversements convoyeurs par l'agence (MEZ-197).
 * Chaque reversement est traité indépendamment : un échec unitaire
 * n'annule pas les autres.
 */
class BulkConfirmOnboardRemittancesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->hasRole('agency_manager')
            && $user->can('onboard-receivables.receive-cash')
            && $user->can('onboard-receivables.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'remittance_uuids' => ['required', 'array', 'min:1', 'max:100'],
            'remittance_uuids.*' => ['required', 'uuid', 'distinct'],
        ];
    }
}
