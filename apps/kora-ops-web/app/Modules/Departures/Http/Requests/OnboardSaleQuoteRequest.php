<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Booking\Models\GroupBookingSetting;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Devis d'un segment pour la vente convoyeur (MEZ-196) : le départ est dans
 * l'URL (celui du convoyeur), le corps ne porte que le segment et le
 * nombre de voyageurs. Les gardes métier (affectation, statut, segment)
 * sont dans OnboardSaleGuard, pas ici.
 */
class OnboardSaleQuoteRequest extends FormRequest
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
            'origin_stop_uuid' => ['required', 'uuid', 'exists:stops,uuid'],
            'destination_stop_uuid' => ['required', 'uuid', 'exists:stops,uuid', 'different:origin_stop_uuid'],
            'passenger_count' => ['sometimes', 'integer', 'min:1', 'max:'.GroupBookingSetting::current()->maximum_passengers],
        ];
    }

    /** @return array<string, array{description: string}> */
    public function bodyParameters(): array
    {
        return [
            'origin_stop_uuid' => ['description' => 'UUID de l\'arrêt de montée (parmi les arrêts restants du départ).'],
            'destination_stop_uuid' => ['description' => 'UUID de l\'arrêt de descente.'],
            'passenger_count' => ['description' => 'Nombre de voyageurs (1 par défaut).'],
        ];
    }
}
