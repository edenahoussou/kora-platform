<?php

namespace App\Modules\Departures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Departures\Actions\BuildConductorCashReportAction;
use App\Modules\Departures\Actions\ConfirmOnboardRemittanceAction;
use App\Modules\Departures\Actions\RejectOnboardRemittanceAction;
use App\Modules\Departures\Http\Requests\ConfirmOnboardRemittanceRequest;
use App\Modules\Departures\Http\Requests\RejectOnboardRemittanceRequest;
use App\Modules\Departures\Http\Resources\OnboardRemittanceResource;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Trésorerie de la vente convoyeur vue par le convoyeur lui-même
 * (MEZ-197, retour lead).
 *
 * « Le convoyeur doit juste pouvoir voir » : il consulte ce qu'il a
 * encaissé en espèces, ce qu'il doit à son agence et l'état de ses
 * remises. La contrepartie agence vit dans OpsOnboardReceivableController.
 *
 * Toutes les routes exigent une session terminal active (`ops.session`) :
 * c'est un écran de téléphone, pas un écran de bureau.
 *
 * @group OPS Mobile — Trésorerie convoyeur
 */
class OpsConductorCashController extends Controller
{
    /**
     * Trésorerie personnelle : espèces encaissées, montant dû à l'agence,
     * remises en attente de confirmation, rapport par départ.
     *
     * @authenticated
     *
     * @response 200 scenario="Trésorerie du convoyeur" {
     *   "data": {
     *     "conductor": { "uuid": "…", "name": "Ibrahim Convoi" },
     *     "agency": { "uuid": "…", "code": "AG-COT-01", "name": "Agence Cotonou" },
     *     "currency": "XOF",
     *     "sales": { "count": 2, "cash_count": 2, "cash_collected": 9000, "momo_declared": 0 },
     *     "cash": { "collected": 9000, "remitted_confirmed": 3000, "declared_pending": 4000, "due_to_agency": 6000, "available_to_declare": 2000 },
     *     "remittances": [ { "uuid": "…", "amount": 4000, "status": "declared", "awaiting": ["conductor"] } ]
     *   }
     * }
     */
    public function show(Request $request, BuildConductorCashReportAction $report): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $report->execute($user),
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }

    /**
     * Confirme la remise d'espèces depuis le téléphone du convoyeur : il
     * atteste avoir remis le montant déclaré. La remise ne se solde qu'une
     * fois l'agence confirmée elle aussi.
     *
     * @authenticated
     *
     * @urlParam remittance string required UUID de la remise. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam amount integer Montant confirmé ; refusé s'il diffère du montant déclaré. Example: 4000
     * @bodyParam note string Note libre. Example: Remis en main propre au guichet.
     *
     * @response 200 scenario="Confirmation apposée" { "data": { "uuid": "…", "status": "declared", "settled": false, "awaiting": ["receiver"] } }
     * @response 422 scenario="Montant différent" { "message": "Le montant confirmé (3500) ne correspond pas au montant déclaré (4000). Signalez l'écart plutôt que de confirmer." }
     */
    public function confirm(
        ConfirmOnboardRemittanceRequest $request,
        OnboardRemittance $remittance,
        ConfirmOnboardRemittanceAction $confirm,
    ): JsonResponse {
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
     * Conteste la remise depuis le téléphone du convoyeur (montant reçu
     * différent, espèces non parvenues…). Le motif est obligatoire.
     *
     * @authenticated
     *
     * @urlParam remittance string required UUID de la remise. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam reason string required Motif du rejet. Example: Je n'ai remis que 3 500 F, pas 4 000 F.
     *
     * @response 200 scenario="Remise rejetée" { "data": { "uuid": "…", "status": "rejected", "rejection_reason": "Je n'ai remis que 3 500 F" } }
     */
    public function reject(
        RejectOnboardRemittanceRequest $request,
        OnboardRemittance $remittance,
        RejectOnboardRemittanceAction $reject,
    ): JsonResponse {
        $rejected = $reject->execute($request->user(), $remittance, $request->string('reason')->toString());

        return response()->json(['data' => OnboardRemittanceResource::make($rejected)->resolve()]);
    }
}
