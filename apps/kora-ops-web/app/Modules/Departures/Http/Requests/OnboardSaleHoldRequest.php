<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Booking\Models\GroupBookingSetting;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Blocage de siège pour la vente convoyeur (MEZ-196). Payload compact : un
 * seul segment (celui du devis), donc `seat_assignments` est déduit —
 * le mobile envoie un siège par voyageur.
 *
 * `payer.phone` et `payer.name` sont déclarés explicitement : le parcours
 * passager les lit sans les valider (fragilité signalée dans MEZ-197),
 * le canal à bord ne reproduit pas ce raccourci.
 */
class OnboardSaleHoldRequest extends FormRequest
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
        $maximumPassengers = GroupBookingSetting::current()->maximum_passengers;

        return [
            'itinerary_quote_uuid' => ['required', 'uuid', 'exists:itinerary_quotes,uuid'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            // Payeur obligatoirement le voyageur : sans payer.phone,
            // ResolvePayerContextAction retomberait sur le téléphone du
            // convoyeur et chaque billet vendu atterrirait dans SES
            // « Mes billets » (effet de bord signalé dans MEZ-197).
            'payer' => ['required', 'array'],
            'payer.type' => ['required', 'in:personal'],
            'payer.phone' => ['required', 'string', 'max:32'],
            'payer.name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'passengers' => ['required', 'array', 'min:1', 'max:'.$maximumPassengers],
            'passengers.*.passenger_index' => ['required', 'integer', 'min:0', 'max:'.($maximumPassengers - 1), 'distinct'],
            'passengers.*.seat_uuid' => ['required', 'uuid', 'exists:seats,uuid'],
        ];
    }

    /**
     * Matrice passager/siège au format attendu par
     * CreateItineraryHoldAction : une jambe unique (leg_order 1).
     *
     * @return list<array{passenger_index: int, seat_assignments: list<array{leg_order: int, seat_uuid: string}>}>
     */
    public function seatAssignments(): array
    {
        /** @var list<array{passenger_index: int, seat_uuid: string}> $passengers */
        $passengers = $this->input('passengers', []);

        return array_map(fn (array $passenger): array => [
            'passenger_index' => (int) $passenger['passenger_index'],
            'seat_assignments' => [[
                'leg_order' => 1,
                'seat_uuid' => (string) $passenger['seat_uuid'],
            ]],
        ], $passengers);
    }

    /** @return array<string, mixed> */
    public function payer(): array
    {
        return $this->input('payer', ['type' => 'personal']);
    }

    /** @return array<string, array{description: string}> */
    public function bodyParameters(): array
    {
        return [
            'itinerary_quote_uuid' => ['description' => 'UUID du devis émis par POST sale/quote.'],
            'idempotency_key' => ['description' => 'Clé d\'idempotence : un rejeu avec la même clé rend la même réservation, sans doublon.'],
            'payer' => ['description' => 'Payeur (voyageur le plus souvent).'],
            'payer.type' => ['description' => 'Toujours « personal » pour la vente convoyeur.'],
            'payer.phone' => ['description' => 'Téléphone du payeur : rattache ou crée son compte voyageur.'],
            'payer.name' => ['description' => 'Nom du payeur, utilisé à la création du compte.'],
            'passengers' => ['description' => 'Voyageurs avec leur siège.'],
            'passengers.*.passenger_index' => ['description' => 'Index du voyageur (0-based, distinct).'],
            'passengers.*.seat_uuid' => ['description' => 'UUID du siège attribué.'],
        ];
    }
}
