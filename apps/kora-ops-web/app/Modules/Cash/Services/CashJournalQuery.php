<?php

namespace App\Modules\Cash\Services;

use App\Models\User;
use App\Modules\Cash\Data\CashSessionStatus;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class CashJournalQuery
{
    public const CHANNELS = ['cash' => 'Espèces', 'mtn_momo' => 'MTN MoMo', 'moov_flooz' => 'Moov Money / Flooz', 'celtiis_cash' => 'Celtiis Cash'];

    public const TYPES = [
        'counter_sale' => 'Vente guichet',
        'counter_sale_cash' => 'Vente guichet espèces',
        'ticket_refund_cash' => 'Remboursement billet en espèces',
        'counter_sale_mobile_money' => 'Vente guichet Mobile Money',
        'parcel_sale_cash' => 'Envoi colis espèces',
        'parcel_sale_mobile_money' => 'Envoi colis Mobile Money',
        'mobile_money_payment' => 'Paiement Mobile Money',
        'cash_payment' => 'Paiement espèces',
        'reversement' => 'Reversement',
        'expense' => 'Dépense',
        'adjustment' => 'Ajustement',
        'onboard_remittance_in' => 'Réception espèces convoyeur',
        'onboard_sale_cash' => 'Vente convoyeur espèces',
        'onboard_sale_momo' => 'Vente convoyeur Mobile Money',
        'onboard_remittance_declared' => 'Reversement déclaré',
        'onboard_remittance_attested' => 'Confirmation du convoyeur',
        'onboard_remittance_rejected' => 'Reversement rejeté',
        'onboard_momo_verified' => 'MoMo convoyeur vérifié',
        'onboard_momo_rejected' => 'MoMo convoyeur rejeté',
    ];

    public const STATUSES = ['posted' => 'Comptabilisé', 'pending' => 'En attente', 'approved' => 'Approuvé', 'rejected' => 'Rejeté', 'reversed' => 'Contrepassé'];

    public const SESSION_STATUSES = ['open' => 'Ouverte', 'pending_approval' => 'En attente d’approbation', 'closed' => 'Clôturée'];

    public const NATURES = ['all', 'movements', 'lifecycle', 'suivi'];

    public const LIFECYCLE_EVENTS = ['session_opened' => 'Ouverture de caisse', 'session_submitted' => 'Soumission pour approbation', 'session_closed' => 'Clôture de caisse', 'session_force_closed' => 'Clôture forcée', 'variance_approved' => 'Écart approuvé'];

    /**
     * Session "courante" de l'agent : celle du jour, ou la dernière encore
     * ouverte quelle que soit sa date (session zombie à clôturer en retard).
     */
    public function session(User $user): ?CashSession
    {
        return CashSession::query()
            ->where('agent_id', $user->getKey())
            ->where('agency_id', $user->agency_id)
            ->where(function (Builder $query): void {
                $query->whereDate('business_date', now()->toDateString())
                    ->orWhere('status', CashSessionStatus::Open->value);
            })
            ->orderByRaw('case when status = ? then 0 else 1 end', [CashSessionStatus::Open->value])
            ->latest('business_date')
            ->latest('id')
            ->first()
            ?->load($this->sessionRelations());
    }

    /**
     * Scope des sessions pour le journal unifié selon les permissions :
     * réseau (tout) -> agence (toutes les sessions de l'agence) -> personnel (ses propres sessions).
     *
     * @param  array{from?: string, to?: string, agent?: string, session_uuid?: string}  $filters
     * @return Builder<CashSession>
     */
    public function journalScopedSessions(User $user, array $filters = []): Builder
    {
        $query = CashSession::query()
            ->latest('business_date')
            ->latest('id');

        if ($user->can('cash.view-network')) {
            if (! empty($filters['agent'])) {
                $query->whereHas('agent', fn (Builder $agent) => $agent->where('uuid', $filters['agent']));
            }
        } elseif ($user->agency_id !== null && $user->can('cash.view-agency')) {
            $query->where('agency_id', $user->agency_id);
            if (! empty($filters['agent'])) {
                $query->whereHas('agent', fn (Builder $agent) => $agent->where('uuid', $filters['agent']));
            }
        } else {
            $query->where('agent_id', $user->getKey());
        }

        if (! empty($filters['from'])) {
            $query->whereDate('business_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('business_date', '<=', $filters['to']);
        }
        if (! empty($filters['session_uuid'])) {
            $query->where('uuid', $filters['session_uuid']);
        }

        return $query;
    }

    /**
     * @param  Builder<CashSession>  $sessions
     * @param  array{q: string, channel: string, status: string, direction: string}  $filters
     * @return Builder<CashMovement>
     */
    public function movementsForSessions(Builder $sessions, array $filters): Builder
    {
        $sessionIds = (clone $sessions)->reorder()->select('cash_sessions.id');
        $query = CashMovement::query()->whereIn('cash_session_id', $sessionIds);

        return $this->applyMovementFilters($query, $filters);
    }

    /**
     * Charge les relations nécessaires à la sérialisation complète d'une
     * session (détail partagé entre la vue agent et la supervision).
     */
    public function loadRelations(CashSession $session): CashSession
    {
        return $session->loadMissing($this->sessionRelations());
    }

    /**
     * @param  array{q: string, channel: string, status: string, direction: string}  $filters
     * @return Builder<CashMovement>
     */
    public function movements(?CashSession $session, array $filters): Builder
    {
        $query = CashMovement::query()->where('cash_session_id', $session?->getKey() ?? 0);

        return $this->applyMovementFilters($query, $filters);
    }

    /**
     * Agences dont les événements convoyeurs (ventes, reversements, MoMo)
     * peuvent apparaître dans le journal : agence de l'utilisateur, ou tout
     * le réseau pour les profils de supervision. Null = pas de suivi.
     *
     * @return list<int>|null
     */
    public function receivableAgencyIds(User $user): ?array
    {
        if ($user->can('onboard-receivables.view-network')) {
            return array_values(Agency::query()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        }

        if ($user->agency_id !== null && $user->can('onboard-receivables.view')) {
            return [$user->agency_id];
        }

        return null;
    }

    /**
     * Journal unifié d'un ensemble de sessions : mouvements financiers,
     * événements de cycle de vie (ouverture, soumission, clôture, approbation)
     * et, si autorisé, événements de suivi convoyeur de l'agence.
     *
     * @param  Builder<CashSession>  $sessions  Scope de sessions déjà autorisé
     * @param  array{q: string, channel: string, status: string, direction: string, nature: string, from: string, to: string, agent: string, session_uuid: string}  $filters
     * @param  list<int>|null  $onboardAgencyIds  Agences visibles pour le suivi convoyeur
     */
    public function operations(Builder $sessions, array $filters, ?array $onboardAgencyIds = null): QueryBuilder
    {
        $sessionIds = (clone $sessions)->reorder()->select('cash_sessions.id');
        $nature = $filters['nature'];
        $legs = [];

        if (in_array($nature, ['all', 'movements'], true)) {
            $legs[] = $this->movementOperationLeg($sessionIds);
        }

        if (in_array($nature, ['all', 'lifecycle'], true)) {
            $legs = [...$legs, ...$this->lifecycleOperationLegs($sessionIds)];
        }

        if ($onboardAgencyIds !== null
            && empty($filters['agent'])
            && in_array($nature, ['all', 'suivi'], true)) {
            $legs = [...$legs, ...$this->onboardOperationLegs($onboardAgencyIds)];
        }

        if ($legs === []) {
            $legs[] = $this->movementOperationLeg($sessionIds)->whereRaw('1 = 0');
        }

        $union = array_shift($legs);
        foreach ($legs as $leg) {
            $union->unionAll($leg);
        }

        $operations = DB::query()->fromSub($union, 'operations');

        if ($filters['q'] !== '') {
            $term = '%'.mb_strtolower($filters['q']).'%';
            $labelled = [
                ...array_keys(array_filter(self::TYPES, fn (string $label): bool => str_contains(mb_strtolower($label), mb_strtolower($filters['q'])))),
                ...array_keys(array_filter(self::LIFECYCLE_EVENTS, fn (string $label): bool => str_contains(mb_strtolower($label), mb_strtolower($filters['q'])))),
            ];
            $operations->where(function (QueryBuilder $query) use ($term, $labelled, $filters): void {
                $query->whereRaw('LOWER(reference) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(destination_label) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(agent_name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(channel) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(event) LIKE ?', [$term])
                    ->orWhereIn('event', $labelled);

                if (str_contains(mb_strtolower($filters['q']), 'convoyeur')) {
                    $query->orWhere('channel', 'onboard');
                }
            });
        }
        if ($filters['channel'] !== 'all') {
            $operations->where('channel', $filters['channel']);
        }
        foreach (['status', 'direction'] as $field) {
            if ($filters[$field] !== 'all') {
                $operations->where($field, $filters[$field]);
            }
        }
        if ($filters['from'] !== '') {
            $operations->whereDate('business_date', '>=', $filters['from']);
        }
        if ($filters['to'] !== '') {
            $operations->whereDate('business_date', '<=', $filters['to']);
        }
        if ($filters['session_uuid'] !== '') {
            $operations->where('session_uuid', $filters['session_uuid']);
        }

        return $operations
            ->orderByDesc('occurred_at')
            ->orderBy('uuid');
    }

    /**
     * @param  Builder<CashSession>  $sessionIds
     * @return Builder<CashMovement>
     */
    private function movementOperationLeg(Builder $sessionIds): Builder
    {
        $query = CashMovement::query()
            ->whereIn('cash_movements.cash_session_id', $sessionIds)
            ->whereNotNull('cash_movements.occurred_at')
            ->join('cash_sessions', 'cash_sessions.id', '=', 'cash_movements.cash_session_id')
            ->join('users', 'users.id', '=', 'cash_sessions.agent_id')
            ->leftJoin('cash_ledgers', 'cash_ledgers.id', '=', 'cash_movements.cash_ledger_id')
            ->leftJoin('agency_payment_accounts', 'agency_payment_accounts.id', '=', 'cash_ledgers.agency_payment_account_id');

        return $query->select([
            'cash_movements.uuid',
            DB::raw("'movement' as kind"),
            'cash_movements.type as event',
            'cash_movements.direction',
            'cash_movements.status',
            'cash_movements.amount',
            'cash_movements.reference',
            'cash_movements.destination_label',
            'cash_movements.occurred_at',
            DB::raw('coalesce(agency_payment_accounts.network, cash_ledgers.kind) as channel'),
            'cash_sessions.uuid as session_uuid',
            'cash_sessions.business_date',
            'users.name as agent_name',
            'cash_ledgers.kind as ledger_kind',
            'agency_payment_accounts.network as account_network',
        ]);
    }

    /**
     * @param  Builder<CashSession>  $sessionIds
     * @return list<Builder<CashSession>>
     */
    private function lifecycleOperationLegs(Builder $sessionIds): array
    {
        $opened = $this->lifecycleLeg(
            $sessionIds,
            "'session_opened'",
            'cash_sessions.opened_at',
            'session_agent.name',
            'cash_sessions.opened_at',
        );
        $submitted = $this->lifecycleLeg(
            $sessionIds,
            "'session_submitted'",
            'cash_sessions.submitted_at',
            'session_agent.name',
            'cash_sessions.submitted_at',
        );
        $closed = $this->lifecycleLeg(
            $sessionIds,
            "case when cash_sessions.force_closed_at is not null then 'session_force_closed' else 'session_closed' end",
            'coalesce(cash_sessions.force_closed_at, cash_sessions.closed_at)',
            'coalesce(session_closer.name, session_agent.name)',
            'cash_sessions.closed_at',
            forcedClose: true,
        );
        $approved = $this->lifecycleLeg(
            $sessionIds,
            "'variance_approved'",
            'cash_sessions.approved_at',
            'coalesce(session_approver.name, session_agent.name)',
            'cash_sessions.approved_at',
            approver: true,
        );

        return [$opened, $submitted, $closed, $approved];
    }

    /**
     * @param  Builder<CashSession>  $sessionIds
     * @param  literal-string  $eventExpression
     * @param  literal-string  $timeExpression
     * @param  literal-string  $actorExpression
     * @param  literal-string  $notNullColumn
     * @return Builder<CashSession>
     */
    private function lifecycleLeg(
        Builder $sessionIds,
        string $eventExpression,
        string $timeExpression,
        string $actorExpression,
        string $notNullColumn,
        bool $forcedClose = false,
        bool $approver = false,
    ): Builder {
        $query = CashSession::query()
            ->whereIn('cash_sessions.id', $sessionIds)
            ->join('users as session_agent', 'session_agent.id', '=', 'cash_sessions.agent_id');

        if ($forcedClose) {
            $query->where(fn (Builder $query) => $query->whereNotNull('cash_sessions.closed_at')->orWhereNotNull('cash_sessions.force_closed_at'))
                ->leftJoin('users as session_closer', 'session_closer.id', '=', 'cash_sessions.force_closed_by');
        } else {
            $query->whereNotNull($notNullColumn);
        }

        if ($approver) {
            $query->leftJoin('users as session_approver', 'session_approver.id', '=', 'cash_sessions.approved_by');
        }

        return $query->select([
            'cash_sessions.uuid',
            DB::raw("'lifecycle' as kind"),
            DB::raw("{$eventExpression} as event"),
            DB::raw('NULL as direction'),
            DB::raw('NULL as status'),
            DB::raw('NULL as amount'),
            DB::raw('NULL as reference'),
            DB::raw('NULL as destination_label'),
            DB::raw("{$timeExpression} as occurred_at"),
            DB::raw('NULL as channel'),
            'cash_sessions.uuid as session_uuid',
            'cash_sessions.business_date',
            DB::raw("{$actorExpression} as agent_name"),
            DB::raw('NULL as ledger_kind'),
            DB::raw('NULL as account_network'),
        ]);
    }

    /**
     * Événements de suivi convoyeur : ventes encaissées à bord, cycles des
     * reversements et décisions Mobile Money. Aucun de ces événements ne
     * touche la caisse — la réception d'un reversement reste un mouvement.
     *
     * @param  list<int>  $agencyIds
     * @return list<Builder<OnboardReceivable>|Builder<OnboardRemittance>>
     */
    private function onboardOperationLegs(array $agencyIds): array
    {
        return [
            $this->onboardSaleLeg($agencyIds),
            $this->onboardRemittanceLeg($agencyIds, 'onboard_remittance_declared', 'declared_at', 'pending', true),
            $this->onboardRemittanceLeg($agencyIds, 'onboard_remittance_attested', 'conductor_confirmed_at', 'pending', false),
            $this->onboardRemittanceLeg($agencyIds, 'onboard_remittance_rejected', 'updated_at', 'rejected', false, true),
            $this->onboardMomoLeg($agencyIds),
        ];
    }

    /**
     * @param  list<int>  $agencyIds
     * @return Builder<OnboardReceivable>
     */
    private function onboardSaleLeg(array $agencyIds): Builder
    {
        return OnboardReceivable::query()
            ->join('payments', 'payments.id', '=', 'onboard_receivables.payment_id')
            ->join('users', 'users.id', '=', 'onboard_receivables.conductor_user_id')
            ->where('payments.status', 'confirmed')
            ->whereIn('onboard_receivables.agency_id', $agencyIds)
            ->select([
                'onboard_receivables.uuid',
                DB::raw("'suivi' as kind"),
                DB::raw("case when onboard_receivables.kind = 'cash_due' then 'onboard_sale_cash' else 'onboard_sale_momo' end as event"),
                DB::raw('NULL as direction'),
                DB::raw("case when onboard_receivables.kind = 'momo_declared' then case onboard_receivables.verification_status when 'verified' then 'posted' when 'rejected' then 'rejected' else 'pending' end when onboard_receivables.status = 'settled' then 'posted' else 'pending' end as status"),
                'onboard_receivables.amount',
                DB::raw('coalesce(payments.provider_reference, CAST(payments.uuid AS TEXT)) as reference'),
                DB::raw('NULL as destination_label'),
                'payments.confirmed_at as occurred_at',
                DB::raw("'onboard' as channel"),
                DB::raw('NULL as session_uuid'),
                DB::raw('date(payments.confirmed_at) as business_date'),
                'users.name as agent_name',
                DB::raw('NULL as ledger_kind'),
                DB::raw('NULL as account_network'),
            ]);
    }

    /**
     * @param  list<int>  $agencyIds
     * @param  literal-string  $event
     * @param  literal-string  $timeColumn
     * @param  literal-string  $status
     * @return Builder<OnboardRemittance>
     */
    private function onboardRemittanceLeg(array $agencyIds, string $event, string $timeColumn, string $status, bool $includeActor, bool $rejectedOnly = false): Builder
    {
        $query = OnboardRemittance::query()
            ->join('users as conductor', 'conductor.id', '=', 'onboard_remittances.conductor_user_id')
            ->leftJoin('users as remittance_actor', 'remittance_actor.id', '=', $includeActor ? 'onboard_remittances.declared_by' : 'onboard_remittances.conductor_confirmed_by')
            ->whereIn('onboard_remittances.agency_id', $agencyIds);

        if ($timeColumn === 'conductor_confirmed_at') {
            $query->whereNotNull('onboard_remittances.conductor_confirmed_at');
        }

        if ($rejectedOnly) {
            $query->where('onboard_remittances.status', 'rejected');
        }

        $agentExpression = $includeActor
            ? 'coalesce(remittance_actor.name, conductor.name)'
            : 'conductor.name';
        $reasonExpression = $rejectedOnly ? 'onboard_remittances.rejection_reason' : 'NULL';

        return $query->select([
            'onboard_remittances.uuid',
            DB::raw("'suivi' as kind"),
            DB::raw("'{$event}' as event"),
            DB::raw('NULL as direction'),
            DB::raw("case when onboard_remittances.status = 'confirmed' then 'posted' when onboard_remittances.status = 'rejected' then 'rejected' else '{$status}' end as status"),
            'onboard_remittances.amount',
            DB::raw('coalesce(onboard_remittances.reference, CAST(onboard_remittances.uuid AS TEXT)) as reference'),
            DB::raw("{$reasonExpression} as destination_label"),
            DB::raw("onboard_remittances.{$timeColumn} as occurred_at"),
            DB::raw("'onboard' as channel"),
            DB::raw('NULL as session_uuid'),
            DB::raw("date(onboard_remittances.{$timeColumn}) as business_date"),
            DB::raw("{$agentExpression} as agent_name"),
            DB::raw('NULL as ledger_kind'),
            DB::raw('NULL as account_network'),
        ]);
    }

    /**
     * @param  list<int>  $agencyIds
     * @return Builder<OnboardReceivable>
     */
    private function onboardMomoLeg(array $agencyIds): Builder
    {
        return OnboardReceivable::query()
            ->join('payments', 'payments.id', '=', 'onboard_receivables.payment_id')
            ->join('users as conductor', 'conductor.id', '=', 'onboard_receivables.conductor_user_id')
            ->leftJoin('users as verifier', 'verifier.id', '=', 'onboard_receivables.verified_by')
            ->where('onboard_receivables.kind', 'momo_declared')
            ->whereIn('onboard_receivables.agency_id', $agencyIds)
            ->whereNotNull('onboard_receivables.verified_at')
            ->whereIn('onboard_receivables.verification_status', ['verified', 'rejected'])
            ->select([
                'onboard_receivables.uuid',
                DB::raw("'suivi' as kind"),
                DB::raw("case when onboard_receivables.verification_status = 'verified' then 'onboard_momo_verified' else 'onboard_momo_rejected' end as event"),
                DB::raw('NULL as direction'),
                DB::raw("case when onboard_receivables.verification_status = 'verified' then 'posted' else 'rejected' end as status"),
                'onboard_receivables.amount',
                DB::raw('coalesce(payments.provider_reference, CAST(payments.uuid AS TEXT)) as reference'),
                DB::raw('NULL as destination_label'),
                'onboard_receivables.verified_at as occurred_at',
                DB::raw("'onboard' as channel"),
                DB::raw('NULL as session_uuid'),
                DB::raw('date(onboard_receivables.verified_at) as business_date'),
                DB::raw('coalesce(verifier.name, conductor.name) as agent_name'),
                DB::raw('NULL as ledger_kind'),
                DB::raw('NULL as account_network'),
            ]);
    }

    /**
     * @param  Builder<CashMovement>  $query
     * @param  array{q: string, channel: string, status: string, direction: string}  $filters
     * @return Builder<CashMovement>
     */
    private function applyMovementFilters(Builder $query, array $filters): Builder
    {
        if ($filters['q'] !== '') {
            $term = '%'.mb_strtolower($filters['q']).'%';
            $types = array_keys(array_filter(self::TYPES, fn (string $label): bool => str_contains(mb_strtolower($label), mb_strtolower($filters['q']))));
            $channels = array_keys(array_filter(self::CHANNELS, fn (string $label): bool => str_contains(mb_strtolower($label), mb_strtolower($filters['q']))));
            $query->where(function (Builder $query) use ($term, $types, $channels): void {
                $query->whereRaw('LOWER(reference) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(destination_label) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(type) LIKE ?', [$term])
                    ->orWhereIn('type', $types)
                    ->orWhereHas('cashLedger', function (Builder $ledger) use ($channels): void {
                        $ledger->whereHas('agencyPaymentAccount', fn (Builder $account) => $account->whereIn('network', $channels));
                        if (in_array('cash', $channels, true)) {
                            $ledger->orWhere('kind', 'cash');
                        }
                    });
            });
        }
        if ($filters['channel'] !== 'all') {
            $query->whereHas('cashLedger', function (Builder $ledger) use ($filters): void {
                if ($filters['channel'] === 'cash') {
                    $ledger->where('kind', 'cash');
                } else {
                    $ledger->whereHas('agencyPaymentAccount', fn (Builder $account) => $account->where('network', $filters['channel']));
                }
            });
        }
        foreach (['status', 'direction'] as $field) {
            if ($filters[$field] !== 'all') {
                $query->where($field, $filters[$field]);
            }
        }

        return $query;
    }

    /** @return array<array-key, mixed> */
    private function sessionRelations(): array
    {
        return [
            'agent',
            'agency',
            'cashRegister',
            'approvedBy',
            'forceClosedBy',
            'ledgers' => fn ($query) => $query
                ->with(['agencyPaymentAccount', 'media'])
                ->withCount('movements')
                ->withSum(['movements as inflows' => fn ($movements) => $movements->whereIn('status', ['posted', 'approved'])->where('direction', 'in')], 'amount')
                ->withSum(['movements as outflows' => fn ($movements) => $movements->whereIn('status', ['posted', 'approved'])->where('direction', 'out')], 'amount'),
        ];
    }
}
