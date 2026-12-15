<?php

namespace App\Modules\Cash\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Cash\Actions\ApproveCashMovementAction;
use App\Modules\Cash\Actions\ApproveCashTransferAction;
use App\Modules\Cash\Actions\ApproveCashVarianceAction;
use App\Modules\Cash\Actions\CloseCashSessionAction;
use App\Modules\Cash\Actions\CreateCashTransferAction;
use App\Modules\Cash\Actions\ForceCloseCashSessionAction;
use App\Modules\Cash\Actions\OpenCashSessionAction;
use App\Modules\Cash\Actions\RecordCashMovementAction;
use App\Modules\Cash\Actions\RejectCashTransferAction;
use App\Modules\Cash\Http\Requests\ApproveCashMovementRequest;
use App\Modules\Cash\Http\Requests\ApproveCashTransferRequest;
use App\Modules\Cash\Http\Requests\ApproveCashVarianceRequest;
use App\Modules\Cash\Http\Requests\CloseCashSessionRequest;
use App\Modules\Cash\Http\Requests\ForceCloseCashSessionRequest;
use App\Modules\Cash\Http\Requests\ListCashMovementsRequest;
use App\Modules\Cash\Http\Requests\StoreCashMovementRequest;
use App\Modules\Cash\Http\Requests\StoreCashSessionRequest;
use App\Modules\Cash\Http\Requests\StoreCashTransferRequest;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Cash\Models\CashTransfer;
use App\Modules\Cash\Services\CashJournalQuery;
use App\Modules\Cash\Services\CashOperationDetailQuery;
use App\Modules\Cash\Services\CashRegisterBalance;
use App\Modules\Cash\Services\CashSupervision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CashSessionController extends Controller
{
    use SerializesCash;

    public function index(
        ListCashMovementsRequest $request,
        CashJournalQuery $journal,
        CashRegisterBalance $balances,
        CashSupervision $supervision,
        CashOperationDetailQuery $operationDetails,
    ): Response {
        $user = $request->user();
        $session = $journal->session($user);
        $filters = $request->filters();
        $scopedSessions = $journal->journalScopedSessions($user, $filters);

        $operations = $journal->operations(
            $scopedSessions,
            $filters,
            $journal->receivableAgencyIds($user),
        )->paginate(15, ['*'], 'page')->withQueryString();

        $sessionDetailUuid = trim((string) $request->input('session_detail', ''));

        $sessionDetail = null;
        if ($sessionDetailUuid !== '') {
            $sessionDetail = function () use ($sessionDetailUuid, $journal, $user): ?array {
                $detailSession = CashSession::query()->where('uuid', $sessionDetailUuid)->first();
                if (! $detailSession) {
                    return null;
                }

                Gate::authorize('view', $detailSession);
                $journal->loadRelations($detailSession);

                return $this->serializeSessionDetail($detailSession, $user);
            };
        }

        $operationDetailUuid = trim((string) $request->input('operation_detail_uuid', ''));
        $operationDetailKind = trim((string) $request->input('operation_detail_kind', ''));
        $operationDetailEvent = trim((string) $request->input('operation_detail_event', ''));
        $operationDetail = null;
        if ($operationDetailUuid !== '' && $operationDetailKind !== '' && $operationDetailEvent !== '') {
            $operationDetail = fn (): ?array => $operationDetails->detail(
                $user,
                $operationDetailKind,
                $operationDetailEvent,
                $operationDetailUuid,
            );
        }

        return Inertia::render('cash', [
            'cashSession' => $this->serializeSession($session),
            'sessionDetail' => $sessionDetail,
            'operationDetail' => $operationDetail,
            'operations' => $operations->through(fn (stdClass $row): array => $this->serializeOperation($row)),
            'filters' => $filters,
            'filterOptions' => [
                'agents' => ($user->can('cash.view-agency') || $user->can('cash.view-network'))
                    ? $this->filterAgents($user)
                    : [],
            ],
            'mobileMoneyAccounts' => $this->serializeAccounts($user->agency_id),
            'cashRegisters' => $this->serializeRegisters($user),
            'agencyBalances' => $this->serializeBalances($user, $balances),
            'recovery' => $supervision->board($user),
            'permissions' => [
                'canOpen' => Gate::allows('create', CashSession::class),
                'canClose' => $session ? Gate::allows('close', $session) : false,
                'canApproveVariance' => $session ? Gate::allows('approveVariance', $session) : false,
                'canCreateMovement' => $user->can('cash.transfer.create'),
                'canApproveMovement' => $user->can('cash.transfer.approve'),
                'canViewAgency' => $user->can('cash.view-agency') || $user->can('cash.view-network'),
            ],
        ]);
    }

    public function reversements(Request $request, CashSupervision $supervision): Response
    {
        $board = $supervision->board($request->user());
        abort_if($board === null, 403);

        return Inertia::render('cash-reversements', [
            'recovery' => $board,
        ]);
    }

    public function forceClose(
        ForceCloseCashSessionRequest $request,
        CashSession $cashSession,
        ForceCloseCashSessionAction $forceCloseCashSession,
    ): RedirectResponse {
        $forceCloseCashSession->execute($cashSession, $request->user(), (string) $request->validated('reason'));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('La session a été clôturée de force.'),
        ]);

        return back();
    }

    public function export(ListCashMovementsRequest $request, CashJournalQuery $journal): StreamedResponse
    {
        $filters = $request->filters();
        $user = $request->user();
        $sessions = $journal->journalScopedSessions($user, $filters);
        $query = $journal->movementsForSessions($sessions, $filters)->with('cashLedger.agencyPaymentAccount');

        $sessionUuid = $filters['session_uuid'];
        $dateSuffix = $sessionUuid !== '' ? $sessionUuid : (
            $filters['from'] !== '' ? $filters['from'] : now()->toDateString()
        );

        return response()->streamDownload(function () use ($query): void {
            $stream = fopen('php://output', 'w');
            if ($stream === false) {
                return;
            }
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['Date', 'Nature', 'Canal', 'Référence', 'Sens', 'Statut', 'Montant'], ';', '"', '');
            foreach ($query->lazyByIdDesc(500) as $movement) {
                $ledger = $movement->cashLedger;
                $channel = $ledger?->kind->value === 'cash' ? 'cash' : $ledger?->agencyPaymentAccount?->network->value;
                $cells = [
                    $movement->occurred_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? '',
                    CashJournalQuery::TYPES[$movement->type] ?? $movement->type,
                    CashJournalQuery::CHANNELS[$channel ?? ''] ?? 'Mobile Money',
                    $movement->reference ?? '',
                    $movement->direction->value === 'in' ? 'Encaissement' : 'Sortie',
                    CashJournalQuery::STATUSES[$movement->status->value],
                    (string) $movement->amount,
                ];
                fputcsv($stream, array_map(fn (string $cell): string => preg_match('/^[\s]*[=+@-]/u', $cell) ? "'".$cell : $cell, $cells), ';', '"', '');
            }
            fclose($stream);
        }, 'encaissements-'.$dateSuffix.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(
        StoreCashSessionRequest $request,
        OpenCashSessionAction $openCashSession,
    ): RedirectResponse {
        $openCashSession->execute($request->user(), $request->ledgerData());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Caisse ouverte. Vous pouvez confirmer le paiement.'),
        ]);

        return back();
    }

    public function close(
        CloseCashSessionRequest $request,
        CashSession $cashSession,
        CloseCashSessionAction $closeCashSession,
    ): RedirectResponse {
        $closeCashSession->execute($cashSession, $request->user(), $request->ledgerData());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('La clôture de caisse a été enregistrée.'),
        ]);

        return back();
    }

    public function approveVariance(
        ApproveCashVarianceRequest $request,
        CashSession $cashSession,
        ApproveCashVarianceAction $approveCashVariance,
    ): RedirectResponse {
        $approveCashVariance->execute($cashSession, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('L’écart de caisse a été approuvé.'),
        ]);

        return back();
    }

    public function storeMovement(
        StoreCashMovementRequest $request,
        RecordCashMovementAction $recordCashMovement,
    ): RedirectResponse {
        $recordCashMovement->execute($request->user(), $request->movementData());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le reversement est en attente de validation.'),
        ]);

        return back();
    }

    public function approveMovement(
        ApproveCashMovementRequest $request,
        CashMovement $movement,
        ApproveCashMovementAction $approveCashMovement,
    ): RedirectResponse {
        $approveCashMovement->execute($movement, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le mouvement a été approuvé.'),
        ]);

        return back();
    }

    public function rejectMovement(
        ApproveCashMovementRequest $request,
        CashMovement $movement,
        ApproveCashMovementAction $approveCashMovement,
    ): RedirectResponse {
        $reason = (string) $request->validated('reason');

        if ($reason === '') {
            return back()->withErrors(['reason' => 'Le motif du rejet est obligatoire.']);
        }

        $approveCashMovement->reject($movement, $request->user(), $reason);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le mouvement a été rejeté.'),
        ]);

        return back();
    }

    public function storeTransfer(
        StoreCashTransferRequest $request,
        CreateCashTransferAction $createCashTransfer,
    ): RedirectResponse {
        $createCashTransfer->execute($request->user(), $request->payload());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le transfert est en attente de validation.'),
        ]);

        return back();
    }

    public function approveTransfer(
        ApproveCashTransferRequest $request,
        CashTransfer $cashTransfer,
        ApproveCashTransferAction $approveCashTransfer,
    ): RedirectResponse {
        $approveCashTransfer->execute($cashTransfer, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le transfert a été publié dans le journal.'),
        ]);

        return back();
    }

    public function rejectTransfer(
        ApproveCashTransferRequest $request,
        CashTransfer $cashTransfer,
        RejectCashTransferAction $rejectCashTransfer,
    ): RedirectResponse {
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return back()->withErrors(['reason' => 'Le motif du rejet est obligatoire.']);
        }

        $rejectCashTransfer->execute($cashTransfer, $request->user(), $reason);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Le transfert a été rejeté.'),
        ]);

        return back();
    }
}
