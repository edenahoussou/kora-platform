<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;

class ParcelOperationRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $routeName = (string) $this->route()?->getName();

        if (str_starts_with($routeName, 'api.v1.parcels.')) {
            return $user->can('parcels.customer');
        }

        return match ($this->route()?->getActionMethod()) {
            'list', 'documents' => $user->can('parcels.view'),
            'assign' => $user->can('parcels.assign'),
            'scan' => $user->can('parcels.scan'),
            'release' => $user->can('parcels.handoff'),
            'correction', 'resolveIncident' => $user->can('parcels.override'),
            'incident' => $user->can('parcels.intake')
                || $user->can('parcels.assign')
                || $user->can('parcels.handoff'),
            'authorizeRefund', 'completeRefund' => $user->can('parcels.finance'),
            'printResult' => $user->can('parcels.intake')
                || $user->can('parcels.handoff'),
            default => false,
        };
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $method = $this->route()?->getActionMethod();

        if ($method === 'incident') {
            $rules = [
                'kind' => ['required', 'in:loss,damage,custody_discrepancy'],
                'description' => ['required', 'string', 'max:2000'],
                'idempotency_key' => ['nullable', 'uuid'],
            ];

            if ($this->isOpsIncidentRoute()) {
                $rules['blocking'] = ['nullable', 'boolean'];
            }

            return $rules;
        }

        return match ($method) {
            'assign' => [
                'departure_uuids' => ['required_without:departure_uuid', 'array', 'min:1', 'max:10'],
                'departure_uuids.*' => ['required', 'uuid', 'distinct', 'exists:departures,uuid'],
                'departure_uuid' => ['required_without:departure_uuids', 'nullable', 'uuid', 'exists:departures,uuid'],
            ],
            'scan' => [
                'reference' => ['required', 'regex:/^KC-[0-9]{8}-[0-9]{5}$/'],
                'stop_uuid' => ['required', 'uuid'],
                'direction' => ['required', 'in:load,unload'],
                'operation_uuid' => ['required', 'uuid'],
                'observed_at' => ['required', 'date'],
            ],
            'release' => [
                'code' => ['required_without:identity_type', 'string', 'size:6'],
                'identity_type' => ['required_without:code', 'in:national_id,passport,driving_licence'],
                'reason' => ['required_with:identity_type', 'string', 'max:500'],
            ],
            'correction', 'resolveIncident' => [
                'reason' => ['required', 'string', 'max:500'],
            ],
            'authorizeRefund' => [
                'payment_uuid' => ['required', 'uuid'],
                'idempotency_key' => ['required', 'uuid'],
                'amount' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'max:500'],
            ],
            'completeRefund' => [
                'proof' => ['required', 'string', 'max:255'],
                'cash_ledger_uuid' => ['nullable', 'uuid'],
            ],
            'printResult' => [
                'print_job_uuid' => ['required', 'uuid'],
                'outcome' => ['required', 'in:printed,failed'],
            ],
            'documents' => [
                'kind' => ['nullable', 'in:label,receipt,return_receipt,handoff_proof'],
            ],
            'list' => [
                'status' => ['nullable', 'string', 'max:32'],
                'reference' => ['nullable', 'string', 'max:17'],
                'counter_hub' => ['nullable', 'uuid'],
                'page' => ['nullable', 'integer', 'min:1'],
            ],
            default => [],
        };
    }

    /** @return array<string, array{description: string}> */
    public function bodyParameters(): array
    {
        if ($this->route()?->getActionMethod() === 'documents') {
            return [
                'kind' => ['description' => 'Document demandé : label (étiquette QR, défaut), receipt (reçu) ou return_receipt (reçu de retour).'],
            ];
        }

        if ($this->route()?->getActionMethod() === 'scan') {
            return [
                'reference' => ['description' => 'Référence du colis, extraite du QR du bordereau (format KC-AAAAMMJJ-NNNNN). Le QR contient l’URL de suivi : n’envoyer que la référence.', 'example' => 'KC-20261222-38616'],
                'stop_uuid' => ['description' => 'UUID de l’arrêt où se trouve réellement le bus, pris dans `stops` du manifeste et confirmé par le convoyeur.'],
                'direction' => ['description' => 'load au chargement en soute, unload au déchargement.', 'example' => 'load'],
                'operation_uuid' => ['description' => 'UUID généré une seule fois par scan sur le terminal, puis renvoyé à l’identique à chaque nouvel essai.'],
                'observed_at' => ['description' => 'Heure du scan sur le terminal, ISO 8601 en UTC (suffixe Z). Renvoyée à l’identique à chaque nouvel essai.', 'example' => '2026-12-22T09:00:00Z'],
            ];
        }

        return [
            'kind' => ['description' => 'Nature du signalement : loss, damage ou custody_discrepancy.', 'example' => 'damage'],
            'description' => ['description' => 'Description factuelle de l’incident, sans code de retrait.'],
            'idempotency_key' => ['description' => 'Clé d’idempotence pour rejouer la déclaration sans créer un second incident.'],
            'blocking' => ['description' => 'Indique si l’incident bloque la suite du parcours.'],
        ];
    }

    private function isOpsIncidentRoute(): bool
    {
        $name = (string) $this->route()?->getName();

        return str_contains($name, '.ops.') || str_starts_with($name, 'parcels.data.');
    }
}
