<?php

namespace App\Modules\Cash\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Cash\Actions\CloseCashSessionAction;
use App\Modules\Cash\Actions\OpenCashSessionAction;
use App\Modules\Cash\Actions\RecordCashMovementAction;
use App\Modules\Cash\Http\Requests\CloseCashSessionRequest;
use App\Modules\Cash\Http\Requests\ListCashMovementsRequest;
use App\Modules\Cash\Http\Requests\StoreCashMovementRequest;
use App\Modules\Cash\Http\Requests\StoreCashSessionRequest;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Cash\Services\CashJournalQuery;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use stdClass;

/**
 * @group Caisse P501
 *
 * @authenticated
 */
final class OpsCashController extends Controller
{
    use SerializesCash;

    private function agent(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->agency_id !== null && $user->hasAnyRole(['agency_manager', 'agency_agent']) && $user->can('cash.view'), 403);

        return $user;
    }

    public function context(Request $request, CashJournalQuery $journal): JsonResponse
    {
        $user = $this->agent($request);
        $session = $journal->session($user);
        $enabled = $user->can('terminal-counter.create') && app(OperationsSettings::class)->terminalCounterEnabled;

        return response()->json(['data' => ['channel' => 'counter', 'agency_uuid' => $user->agency?->uuid, 'registers' => $this->serializeRegisters($user), 'accounts' => $this->serializeAccounts($user->agency_id), 'enabled' => $enabled, 'canOpen' => $enabled && $session?->status->value !== 'open' && Gate::allows('create', CashSession::class), 'canClose' => $session && Gate::allows('close', $session), 'canCreateMovement' => $user->can('cash.transfer.create')]]);
    }

    public function session(Request $request, CashJournalQuery $journal): JsonResponse
    {
        return response()->json(['data' => $this->serializeSession($journal->session($this->agent($request)))]);
    }

    public function detail(Request $request, CashSession $cashSession, CashJournalQuery $journal): JsonResponse
    {
        $user = $this->agent($request);
        abort_unless($cashSession->agency_id === $user->agency_id, 403);
        Gate::authorize('view', $cashSession);
        abort_if($request->routeIs('*.report') && $cashSession->status->value === 'open', 409);

        return response()->json(['data' => $this->serializeSessionDetail($journal->loadRelations($cashSession), $user)]);
    }

    public function operations(ListCashMovementsRequest $request, CashJournalQuery $journal): JsonResponse
    {
        $user = $this->agent($request);
        $filters = $request->filters();
        $sessions = $journal->journalScopedSessions($user, $filters)->where('agency_id', $user->agency_id);

        return response()->json($journal->operations($sessions, $filters, $journal->receivableAgencyIds($user))->paginate(15)->withQueryString()->through(fn (stdClass $row): array => $this->serializeOperation($row)));
    }

    public function open(StoreCashSessionRequest $request, OpenCashSessionAction $open, CashJournalQuery $journal): JsonResponse
    {
        $user = $this->agent($request);
        abort_unless($user->can('terminal-counter.create') && app(OperationsSettings::class)->terminalCounterEnabled, 403);
        $request->validate(['cash_register_uuid' => 'required|uuid']);

        return $this->detail($request, $open->execute($user, $request->ledgerData()), $journal)->setStatusCode(201);
    }

    public function close(CloseCashSessionRequest $request, CashSession $cashSession, CloseCashSessionAction $close, CashJournalQuery $journal): JsonResponse
    {
        $user = $this->agent($request);
        abort_unless($cashSession->agent_id === $user->id && $cashSession->agency_id === $user->agency_id, 403);

        return $this->detail($request, $close->execute($cashSession, $user, $request->ledgerData()), $journal);
    }

    public function movement(StoreCashMovementRequest $request, RecordCashMovementAction $record): JsonResponse
    {
        $movement = $record->execute($this->agent($request), $request->movementData());

        return response()->json(['data' => ['uuid' => $movement->uuid, 'status' => $movement->status->value, 'amount' => (int) $movement->amount]], 201);
    }
}
