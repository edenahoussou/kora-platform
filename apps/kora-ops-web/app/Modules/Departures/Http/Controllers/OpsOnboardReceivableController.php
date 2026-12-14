<?php

namespace App\Modules\Departures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Departures\Actions\ConfirmOnboardRemittanceAction;
use App\Modules\Departures\Actions\RecordOnboardRemittanceAction;
use App\Modules\Departures\Actions\RejectOnboardRemittanceAction;
use App\Modules\Departures\Actions\VerifyOnboardMomoAction;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Http\Requests\BulkConfirmOnboardRemittancesRequest;
use App\Modules\Departures\Http\Requests\BulkVerifyOnboardMomoRequest;
use App\Modules\Departures\Http\Requests\ConfirmOnboardRemittanceRequest;
use App\Modules\Departures\Http\Requests\RejectOnboardRemittanceRequest;
use App\Modules\Departures\Http\Requests\StoreOnboardRemittanceRequest;
use App\Modules\Departures\Http\Requests\VerifyOnboardMomoRequest;
use App\Modules\Departures\Http\Resources\OnboardRemittanceResource;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Suivi financier des ventes convoyeur côté direction / OPS (MEZ-197) :
 * créances des convoyeurs et des agences (espèces à reverser, MoMo déclarés
 * à vérifier), enregistrement des reversements et rapprochement Mobile
 * Money.
 *
 * Ces endpoints restent actifs même si le feature flag de vente est coupé :
 * désactiver la vente ne doit pas empêcher de solder l'existant.
 *
 * Isolation : `onboard-receivables.view` limite à l'agence de l'appelant,
 * `onboard-receivables.view-network` ouvre la vue réseau.
 *
 * @group OPS — Créances vente convoyeur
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
     * @queryParam agency_uuid string Filtre par agence porteuse. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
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
            ->with(['conductor', 'agency', 'departure.line', 'payment'])
            ->when(! $user->can('onboard-receivables.view-network'), fn ($query) => $query->where('agency_id', $user->agency_id))
            ->when($request->query('conductor_uuid'), fn ($query, $uuid) => $query->whereHas('conductor', fn ($c) => $c->where('uuid', $uuid)))
            ->when($request->query('departure_uuid'), fn ($query, $uuid) => $query->whereHas('departure', fn ($d) => $d->where('uuid', $uuid)))
            ->when($request->query('agency_uuid'), fn ($query, $uuid) => $query->whereHas('agency', fn ($a) => $a->where('uuid', $uuid)))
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
     * Enregistre un reversement d'espèces (partiel ou global), nominatif
     * (`conductor_uuid`) ou par agence (`agency_uuid`). Affectation FIFO aux
     * créances espèces ouvertes du porteur, dans la même transaction ; un
     * montant supérieur au restant dû est refusé.
     *
     * @authenticated
     *
     * @bodyParam conductor_uuid string UUID du convoyeur qui reverse (exclusif avec agency_uuid). Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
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
        $user = $request->user();
        $amount = (int) $request->integer('amount');
        $reference = $request->input('reference');

        $conductor = User::query()
            ->where('uuid', $request->string('conductor_uuid')->toString())
            ->firstOrFail();

        $result = $recordRemittance->execute(
            manager: $user,
            conductor: $conductor,
            amount: $amount,
            reference: $reference,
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
    public function verifyMomo(VerifyOnboardMomoRequest $request, OnboardReceivable $receivable, VerifyOnboardMomoAction $verify): JsonResponse
    {
        $receivable = $verify->execute($request->user(), $receivable, OnboardMomoVerificationStatus::from($request->string('decision')->toString()), $request->input('note'));

        return response()->json(['data' => $this->serialize($receivable->fresh(['conductor', 'departure.line', 'payment']))]);
    }

    /**
     * Liste des remises d'espèces avec l'état de double confirmation :
     * qui a déclaré, qui a confirmé, ce qui reste en attente.
     *
     * @authenticated
     *
     * @queryParam status string declared | confirmed | rejected. Example: declared
     * @queryParam conductor_uuid string Filtre par convoyeur. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     * @queryParam agency_uuid string Filtre par agence porteuse. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 200 scenario="Remises" { "data": [ { "uuid": "…", "amount": 4000, "status": "declared", "awaiting": ["conductor"], "conductor_confirmed_at": null, "receiver_confirmed_at": "2026-12-13T10:00:00+00:00" } ] }
     */
    public function remittances(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->can('onboard-receivables.view') || $user?->can('onboard-receivables.view-network'), 403);

        $remittances = OnboardRemittance::query()
            ->with(['conductor', 'agency', 'declarer', 'conductorConfirmer', 'receiverConfirmer'])
            ->when(! $user->can('onboard-receivables.view-network'), fn ($query) => $query->where('agency_id', $user->agency_id))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('conductor_uuid'), fn ($query, $uuid) => $query->whereHas('conductor', fn ($c) => $c->where('uuid', $uuid)))
            ->when($request->query('agency_uuid'), fn ($query, $uuid) => $query->whereHas('agency', fn ($a) => $a->where('uuid', $uuid)))
            ->orderByDesc('created_at')
            ->paginate(50);

        return response()->json([
            'data' => $remittances->getCollection()
                ->map(fn (OnboardRemittance $remittance): array => OnboardRemittanceResource::make($remittance)->resolve())
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $remittances->currentPage(),
                'last_page' => $remittances->lastPage(),
                'total' => $remittances->total(),
            ],
        ]);
    }

    /**
     * Confirmation de réception par l'agence : elle atteste avoir reçu
     * l'espèce. Une remise de convoyeur n'est soldée qu'une fois sa
     * confirmation et celle du convoyeur réunies.
     *
     * @authenticated
     *
     * @urlParam remittance string required UUID de la remise. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam amount integer Montant reçu ; refusé s'il diffère du montant déclaré. Example: 4000
     * @bodyParam note string Note libre. Example: Compté au guichet en présence du convoyeur.
     *
     * @response 200 scenario="Confirmation agence apposée" { "data": { "uuid": "…", "status": "declared", "settled": false, "awaiting": ["conductor"] } }
     */
    public function confirmRemittance(
        ConfirmOnboardRemittanceRequest $request,
        OnboardRemittance $remittance,
        ConfirmOnboardRemittanceAction $confirm,
    ): JsonResponse {
        // Le côté est décidé par l'action selon l'identité de l'appelant :
        // le convoyeur confirme sa propre remise, l'agence la sienne. Pas de
        // pré-contrôle de permission ici, sinon le convoyeur serait exclu.
        $result = $confirm->execute(
            $request->user(),
            $remittance,
            $request->has('amount') ? $request->integer('amount') : null,
            $request->input('note'),
        );

        return response()->json([
            'data' => [
                ...OnboardRemittanceResource::make($result['remittance'])->resolve(),
                'side' => $result['side'],
                'settled' => $result['settled'],
            ],
        ]);
    }

    /**
     * Rejet d'une remise contestée par l'agence (espèces non parvenues ou
     * montant différent). Motif obligatoire ; la dette est rouverte.
     *
     * @authenticated
     *
     * @urlParam remittance string required UUID de la remise. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam reason string required Motif du rejet. Example: Le convoyeur n'a remis que 3 500 F.
     *
     * @response 200 scenario="Remise rejetée" { "data": { "uuid": "…", "status": "rejected", "rejection_reason": "Le convoyeur n'a remis que 3 500 F" } }
     */
    public function rejectRemittance(
        RejectOnboardRemittanceRequest $request,
        OnboardRemittance $remittance,
        RejectOnboardRemittanceAction $reject,
    ): JsonResponse {
        $rejected = $reject->execute($request->user(), $remittance, $request->string('reason')->toString());

        return response()->json(['data' => OnboardRemittanceResource::make($rejected)->resolve()]);
    }

    /**
     * Rapprochement en masse de déclarations Mobile Money : même décision
     * pour un lot. Chaque créance est traitée seule ; les échecs unitaires
     * sont renvoyés sans annuler les succès.
     *
     * @authenticated
     *
     * @bodyParam receivable_uuids string[] required UUIDs des créances (1-100). Example: ["9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e"]
     * @bodyParam decision string required verified | rejected. Example: verified
     * @bodyParam note string Requis si rejected. Example: Dépôts vérifiés sur le relevé MTN.
     *
     * @response 200 scenario="Lot traité" { "data": { "processed": 3, "failed": [] } }
     */
    public function verifyMomoBulk(BulkVerifyOnboardMomoRequest $request, VerifyOnboardMomoAction $verify): JsonResponse
    {
        $user = $request->user();
        $decision = OnboardMomoVerificationStatus::from($request->string('decision')->toString());
        $note = $request->input('note');

        $result = $this->bulk(array_values($request->array('receivable_uuids')), function (string $uuid) use ($user, $verify, $decision, $note): void {
            $receivable = OnboardReceivable::query()->where('uuid', $uuid)->first()
                ?? throw ValidationException::withMessages(['receivable' => 'Créance introuvable.']);
            $verify->execute($user, $receivable, $decision, $note);
        });

        return response()->json(['data' => $result]);
    }

    /**
     * Réception en masse de reversements convoyeurs par l'agence : même
     * session de caisse créditée pour chaque reversement soldé. Les
     * échecs unitaires (session absente, montant déjà réglé…) sont
     * renvoyés sans annuler les succès.
     *
     * @authenticated
     *
     * @bodyParam remittance_uuids string[] required UUIDs des reversements (1-100). Example: ["9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e"]
     *
     * @response 200 scenario="Lot traité" { "data": { "processed": 2, "failed": [{ "uuid": "…", "message": "Le convoyeur doit confirmer en premier." }] } }
     */
    public function confirmRemittancesBulk(BulkConfirmOnboardRemittancesRequest $request, ConfirmOnboardRemittanceAction $confirm): JsonResponse
    {
        $user = $request->user();

        $result = $this->bulk(array_values($request->array('remittance_uuids')), function (string $uuid) use ($user, $confirm): void {
            $remittance = OnboardRemittance::query()->where('uuid', $uuid)->first()
                ?? throw ValidationException::withMessages(['remittance' => 'Reversement introuvable.']);
            $confirm->execute($user, $remittance, null, null);
        });

        return response()->json(['data' => $result]);
    }

    /**
     * @param  list<string>  $uuids
     * @param  callable(string): void  $handler
     * @return array{processed: int, failed: list<array{uuid: string, message: string}>}
     */
    private function bulk(array $uuids, callable $handler): array
    {
        $processed = 0;
        $failed = [];

        foreach ($uuids as $uuid) {
            try {
                $handler($uuid);
                $processed++;
            } catch (ValidationException $exception) {
                $failed[] = ['uuid' => $uuid, 'message' => (string) collect($exception->errors())->flatten()->first()];
            } catch (HttpException $exception) {
                $failed[] = ['uuid' => $uuid, 'message' => $exception->getMessage() !== '' ? $exception->getMessage() : 'Action non autorisée.'];
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(OnboardReceivable $receivable): array
    {
        return [
            'uuid' => $receivable->uuid,
            'holder_type' => $receivable->holder_type->value,
            'holder' => ['type' => OnboardHolderType::User->value,
                'user_uuid' => $receivable->conductor?->uuid,
                'user_name' => $receivable->conductor?->name,
            ],
            'kind' => $receivable->kind->value,
            'amount' => (int) $receivable->amount,
            'currency' => $receivable->currency,
            'status' => $receivable->status->value,
            'remitted_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->remittedAmount() : null,
            'declared_pending_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->declaredPendingAmount() : null,
            'outstanding_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->outstandingAmount() : null,
            'available_amount' => $receivable->kind === OnboardReceivableKind::CashDue ? $receivable->availableAmount() : null,
            'verification_status' => $receivable->verification_status?->value,
            'verification_note' => $receivable->verification_note,
            // Vendeur qui a encaissé, même quand la créance est portée par
            // l'agence : sert à savoir qui était au terminal.
            'seller' => [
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
