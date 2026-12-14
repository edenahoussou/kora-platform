<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Support\Collection;

/**
 * Trésorerie personnelle du convoyeur (MEZ-197, retour lead).
 *
 * « Le convoyeur doit juste pouvoir voir […] savoir qu'actuellement il a
 * vendu tel nombre en espèces et il a tel montant en espèces qu'il doit
 * retourner à une agence […] prévoir un petit rapport pour lui-même. »
 *
 * Tout est dérivé du journal (créances + remises), rien n'est stocké :
 * - `collected` : espèces encaissées par lui, tous départs confondus ;
 * - `remitted_confirmed` : ce que l'agence et lui ont confirmé ;
 * - `declared_pending` : déclaré par l'agence, en attente d'une des deux
 *   confirmations ;
 * - `due_to_agency` : ce qu'il doit encore, en espèces ;
 * - `available_to_declare` : ce qu'il reste à déclarer sans doublon.
 */
class BuildConductorCashReportAction
{
    /**
     * @return array<string, mixed>
     */
    public function execute(User $conductor): array
    {
        $receivables = OnboardReceivable::query()
            ->with(['departure.line', 'payment', 'agency'])
            ->where('holder_type', OnboardHolderType::User->value)
            ->where('conductor_user_id', $conductor->getKey())
            ->orderByDesc('created_at')
            ->get();

        $cashReceivables = $receivables->where('kind', OnboardReceivableKind::CashDue);
        $momoReceivables = $receivables->where('kind', OnboardReceivableKind::MomoDeclared);

        $history = OnboardRemittance::query()
            ->where('holder_type', OnboardHolderType::User->value)
            ->where('conductor_user_id', $conductor->getKey());
        $totals = (clone $history)
            ->selectRaw('status, SUM(amount) AS total')
            ->groupBy('status')
            ->toBase()->pluck('total', 'status');
        $remittances = $history->with(['declarer', 'conductorConfirmer', 'receiverConfirmer', 'agency'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        $collected = (int) $cashReceivables->sum(fn (OnboardReceivable $r): int => (int) $r->amount);
        $remittedConfirmed = (int) $totals->get(OnboardRemittanceStatus::Confirmed->value, 0);
        $declaredPending = (int) $totals->get(OnboardRemittanceStatus::Declared->value, 0);
        $dueToAgency = (int) $cashReceivables->sum(
            fn (OnboardReceivable $r): int => $r->outstandingAmount()
        );
        $availableToDeclare = (int) $cashReceivables->sum(
            fn (OnboardReceivable $r): int => $r->availableAmount()
        );

        $agency = $conductor->agency;

        return [
            'conductor' => [
                'uuid' => $conductor->uuid,
                'name' => $conductor->name,
            ],
            'agency' => $agency === null ? null : [
                'uuid' => $agency->uuid,
                'code' => $agency->code,
                'name' => $agency->name,
            ],
            'currency' => $this->currencyOf($cashReceivables, $momoReceivables),
            'sales' => [
                'count' => $cashReceivables->count() + $momoReceivables->count(),
                'cash_count' => $cashReceivables->count(),
                'cash_collected' => $collected,
                'momo_declared' => (int) $momoReceivables->sum(fn (OnboardReceivable $r): int => (int) $r->amount),
                'by_departure' => $this->byDeparture($cashReceivables),
                'recent' => $this->recentSales($cashReceivables->take(10)),
            ],
            'cash' => [
                'collected' => $collected,
                'remitted_confirmed' => $remittedConfirmed,
                'declared_pending' => $declaredPending,
                'due_to_agency' => $dueToAgency,
                'available_to_declare' => $availableToDeclare,
            ],
            'remittances' => $remittances
                ->map(fn (OnboardRemittance $remittance): array => $this->serializeRemittance($remittance))
                ->values()
                ->all(),
            'receivables' => $cashReceivables
                ->map(fn (OnboardReceivable $receivable): array => $this->serializeReceivable($receivable))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, OnboardReceivable>  $cashReceivables
     * @return array<int, array<string, mixed>>
     */
    private function byDeparture(Collection $cashReceivables): array
    {
        return $cashReceivables
            ->groupBy(fn (OnboardReceivable $r): string => (string) $r->departure?->uuid)
            ->map(function (Collection $group): array {
                /** @var OnboardReceivable $first */
                $first = $group->first();

                return [
                    'departure_uuid' => $first->departure?->uuid,
                    'line_code' => $first->departure?->line?->code,
                    'departure_date' => $first->departure?->departure_date?->toDateString(),
                    'departure_time' => $first->departure === null
                        ? null
                        : substr((string) $first->departure->departure_time, 0, 5),
                    'sales_count' => $group->count(),
                    'cash_collected' => (int) $group->sum(fn (OnboardReceivable $r): int => (int) $r->amount),
                    'outstanding_amount' => (int) $group->sum(
                        fn (OnboardReceivable $r): int => $r->outstandingAmount()
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, OnboardReceivable>  $receivables
     * @return array<int, array<string, mixed>>
     */
    private function recentSales(Collection $receivables): array
    {
        return $receivables
            ->map(fn (OnboardReceivable $receivable): array => [
                'uuid' => $receivable->uuid,
                'departure_uuid' => $receivable->departure?->uuid,
                'line_code' => $receivable->departure?->line?->code,
                'amount' => (int) $receivable->amount,
                'currency' => $receivable->currency,
                'status' => $receivable->status->value,
                'outstanding_amount' => $receivable->outstandingAmount(),
                'created_at' => $receivable->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeReceivable(OnboardReceivable $receivable): array
    {
        return [
            'agency_uuid' => $receivable->agency?->uuid,
            'uuid' => $receivable->uuid,
            'departure_uuid' => $receivable->departure?->uuid,
            'line_code' => $receivable->departure?->line?->code,
            'amount' => (int) $receivable->amount,
            'currency' => $receivable->currency,
            'status' => $receivable->status->value,
            'remitted_amount' => $receivable->remittedAmount(),
            'declared_pending_amount' => $receivable->declaredPendingAmount(),
            'outstanding_amount' => $receivable->outstandingAmount(),
            'available_amount' => $receivable->availableAmount(),
            'created_at' => $receivable->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRemittance(OnboardRemittance $remittance): array
    {
        $awaiting = [];

        if ($remittance->status === OnboardRemittanceStatus::Declared) {
            if ($remittance->conductor_confirmed_at === null) {
                $awaiting[] = 'conductor';
            }
            if ($remittance->receiver_confirmed_at === null) {
                $awaiting[] = 'receiver';
            }
        }

        return [
            'agency_uuid' => $remittance->agency?->uuid,
            'uuid' => $remittance->uuid,
            'amount' => (int) $remittance->amount,
            'currency' => $remittance->currency,
            'status' => $remittance->status->value,
            'status_label' => $remittance->status->label(),
            'reference' => $remittance->reference,
            'declared_at' => $remittance->declared_at?->toIso8601String(),
            'declared_by' => $remittance->declarer === null ? null : [
                'uuid' => $remittance->declarer->uuid,
                'name' => $remittance->declarer->name,
            ],
            'conductor_confirmed_at' => $remittance->conductor_confirmed_at?->toIso8601String(),
            'receiver_confirmed_at' => $remittance->receiver_confirmed_at?->toIso8601String(),
            'awaiting' => $awaiting,
            'rejection_reason' => $remittance->rejection_reason,
            'created_at' => $remittance->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, OnboardReceivable>  $cash
     * @param  Collection<int, OnboardReceivable>  $momo
     */
    private function currencyOf(Collection $cash, Collection $momo): string
    {
        /** @var OnboardReceivable|null $first */
        $first = $cash->first() ?? $momo->first();

        return $first->currency ?? 'XOF';
    }
}
