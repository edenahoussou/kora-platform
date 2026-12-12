<?php

namespace App\Modules\Departures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Departures\Actions\RecordOnboardRemittanceAction;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Http\Requests\StoreOnboardRemittanceRequest;
use App\Modules\Departures\Http\Requests\VerifyOnboardMomoRequest;
use App\Modules\Departures\Models\OnboardReceivable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Suivi financier des ventes à bord côté direction / OPS (MEZ-197) :
 * créances des convoyeurs (espèces à reverser, MoMo déclarés à vérifier),
 * enregistrement des reversements et rapprochement Mobile Money.
 *
 * Ces endpoints restent actifs même si le feature flag de vente est coupé :
 * désactiver la vente ne doit pas empêcher de solder l'existant.
 *
 * Isolation : `onboard-receivables.view` limite à l'agence de l'appelant,
 * `onboard-receivables.view-network` ouvre la vue réseau.
 *
 * @group OPS — Créances vente à bord
 */
class OpsOnboardReceivableController extends Controller
{
    /**
     * Liste des créances convoyeur (« à récupérer chez le convoyeur »).
     *
     * @authenticated
     *
     * @queryParam conductor_uuid string Filtre par convoyeur. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     * @queryParam departure_uuid string Filtre par départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     * @queryParam kind string cash_due | momo_declared. Example: cash_due
     * @queryParam status string pending | partially_remitted | settled. Example: pending
     *
     * @response 200 scenario="Liste" { "data": [ { "uuid": "…", "kind": "cash_due", "amount": 50000, "remitted_amount": 30000, "outstanding_amount": 20000, "status": "partially_remitted" } ] }
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->can('onboard-receivables.view') || $user?->can('onboard-receivables.view-network'), 403);

        $receivables = OnboardReceivable::query()
            ->with(['conductor', 'departure.line', 'payment'])
            ->when(! $user->can('onboard-receivables.view-network'), fn ($query) => $query->where('agency_id', $user->agency_id))
            ->when($request->query('conductor_uuid'), fn ($query, $uuid) => $query->whereHas('conductor', fn ($c) => $c->where('uuid', $uuid)))
            ->when($request->query('departure_uuid'), fn ($query, $uuid) => $query->whereHas('departure', fn ($d) => $d->where('uuid', $uuid)))
            ->when($request->query('kind'), fn ($query, $kind) => $query->where('kind', $kind))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(50);

        return response()->json([
            'data' => $receivables->getCollection()->map(fn (OnboardReceivable $receivable): array => $this->serialize($receivable))->values()->all(),
            'meta' => [
                'current_page' => $receivables->currentPage(),
                'last_page' => $receivables->lastPage(),
                'total' => $receivables->total(),
            ],
        ]);
    }

    /**
     * Enregistre un reversement d'espèces du convoyeur (partiel ou global).
     * Affectation FIFO aux créances espèces ouvertes, dans la même
     * transaction ; un montant supérieur au restant dû est refusé.
     *
     * @authenticated
     *
     * @bodyParam conductor_uuid string required UUID du convoyeur qui reverse. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     * @bodyParam amount integer required Montant reversé (<= total restant dû). Example: 50000
     * @bodyParam reference string Référence libre de la remise. Example: REM-2026-12-12-01
     *
     * @response 201 scenario="Reversement enregistré" { "data": { "remittance_uuid": "…", "amount": 50000, "allocations": [ { "receivable_uuid": "…", "amount": 50000 } ] } }
     * @response 422 scenario="Montant supérieur au dû" { "message": "Le montant dépasse le total restant à reverser (30000).", "errors": { "amount": ["…"] } }
     */
    public function remit(
        StoreOnboardRemittanceRequest $request,
        RecordOnboardRemittanceAction $recordRemittance,
    ): JsonResponse {
        $conductor = User::query()
            ->where('uuid', $request->string('conductor_uuid')->toString())
            ->firstOrFail();

        // Isolation agence : hors vue réseau, on ne reverse que pour un
        // convoyeur de son agence.
        $user = $request->user();
        abort_unless($user->can('onboard-receivables.view-network') || $conductor->agency_id === $user->agency_id, 403);

        $result = $recordRemittance->execute(
            manager: $user,
            conductor: $conductor,
            amount: (int) $request->integer('amount'),
            reference: $request->input('reference'),
        );

        return response()->json([
            'data' => [
                'remittance_uuid' => $result['remittance']->uuid,
                'amount' => (int) $result['remittance']->amount,
                'currency' => $result['remittance']->currency,
                'status' => $result['remittance']->status->value,
                'allocations' => $result['allocations'],
            ],
        ], 201);
    }

    /**
     * Rapprochement d'une déclaration Mobile Money faite à bord : marque la
     * créance vérifiée (fonds arrivés → soldée) ou rejetée (anomalie).
     *
     * @authenticated
     *
     * @urlParam receivable string required UUID de la créance. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam decision string required verified | rejected. Example: verified
     * @bodyParam note string Note de rapprochement. Example: Vu sur le compte MTN agence le 12/12.
     *
     * @response 200 scenario="Déclaration rapprochée" { "data": { "uuid": "…", "verification_status": "verified", "status": "settled" } }
     * @response 422 scenario="Pas une déclaration MoMo en attente" { "message": "Cette créance n’est pas une déclaration Mobile Money en attente.", "errors": { "receivable": ["…"] } }
     */
    public function verifyMomo(VerifyOnboardMomoRequest $request, OnboardReceivable $receivable): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('onboard-receivables.view-network') || $receivable->agency_id === $user->agency_id, 403);

        if ($receivable->kind !== OnboardReceivableKind::MomoDeclared
            || $receivable->verification_status !== OnboardMomoVerificationStatus::Pending) {
            throw ValidationException::withMessages([
                'receivable' => 'Cette créance n’est pas une déclaration Mobile Money en attente.',
            ]);
        }

        $decision = OnboardMomoVerificationStatus::from($request->string('decision')->toString());

        $receivable->update([
            'verification_status' => $decision,
            'verified_by' => $user->getKey(),
            'verified_at' => now(),
            'verification_note' => $request->input('note'),
            // Fonds vérifiés : plus rien à récupérer. Rejeté : la créance
            // reste ouverte et visible comme anomalie (qualification de la
            // dette = règle entreprise, pas technique).
            'status' => $decision === OnboardMomoVerificationStatus::Verified
                ? OnboardReceivableStatus::Settled
                : $receivable->status,
        ]);

        activity('onboard-sales')
            ->event('momo_'.$decision->value)
            ->performedOn($receivable)
            ->causedBy($user)
            ->withProperties([
                'receivable_uuid' => $receivable->uuid,
                'payment_uuid' => $receivable->payment?->uuid,
                'conductor_uuid' => $receivable->conductor?->uuid,
                'amount' => (int) $receivable->amount,
                'currency' => $receivable->currency,
                'decision' => $decision->value,
                'note' => $request->input('note'),
            ])
            ->log('onboard_sale.momo.'.$decision->value);

        return response()->json(['data' => $this->serialize($receivable->fresh(['conductor', 'departure.line', 'payment']))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(OnboardReceivable $receivable): array
    {
        return [
            'uuid' => $receivable->uuid,
            'kind' => $receivable->kind->value,
            'amount' => (int) $receivable->amount,
            'currency' => $receivable->currency,
            'status' => $receivable->status->value,
            'remitted_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->remittedAmount() : null,
            'outstanding_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->outstandingAmount() : null,
            'verification_status' => $receivable->verification_status?->value,
            'verification_note' => $receivable->verification_note,
            'conductor' => [
                'uuid' => $receivable->conductor?->uuid,
                'name' => $receivable->conductor?->name,
            ],
            'departure_uuid' => $receivable->departure?->uuid,
            'payment' => [
                'uuid' => $receivable->payment?->uuid,
                'method' => $receivable->payment?->method?->value,
                'provider_reference' => $receivable->payment?->provider_reference,
                'payer_phone' => $receivable->payment?->payer_phone,
            ],
            'created_at' => $receivable->created_at?->toIso8601String(),
        ];
    }
}
