<?php

namespace App\Modules\Cash\Services;

use App\Models\User;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Carbon;

final class CashSupervision
{
    public function __construct(private CashRegisterBalance $balances) {}

    /** @param array<string,string> $filters
     * @return array{agencies:mixed,people:list<array<string,mixed>>,totals:array<string,int>,rows:array<int,array<string,mixed>>}
     */
    public function report(User $user, array $filters): array
    {
        $network = $user->can('onboard-receivables.view-network');
        abort_unless($network || ($user->agency_id !== null && $user->can('onboard-receivables.view')), 403);
        $agencies = Agency::query()->when(! $network, fn ($q) => $q->whereKey($user->agency_id))->orderBy('name')->get();
        $scope = $agencies->filter(fn ($agency) => empty($filters['agency']) || $agency->uuid === $filters['agency']);
        $ids = $scope->modelKeys();
        $until = Carbon::parse($filters['to'] ?? now())->endOfDay();
        $from = $filters['from'] ?? '';
        $rows = [];
        $people = [];
        $totals = ['Espèces disponibles' => 0, 'Espèces réservées' => 0, 'Solde Mobile Money' => 0, 'Guichet Web' => 0, 'Guichet P501' => 0, 'Convoyeurs' => 0, 'Billets' => 0, 'Espèces collectées' => 0, 'Espèces dues' => 0, 'En attente' => 0, 'Réceptionné' => 0, 'MoMo à vérifier' => 0, 'MoMo rejeté' => 0, 'Entrées' => 0, 'Sorties' => 0];
        foreach ($ids as $id) {
            $totals['Solde Mobile Money'] += $this->balances->agencyTotals($id)['mobile_money'];
        }
        foreach (CashRegister::query()->whereIn('agency_id', $ids)->where('status', 'active')->get() as $register) {
            $totals['Espèces disponibles'] += $this->balances->available($register);
            $totals['Espèces réservées'] += $this->balances->reserved($register);
        }
        $totals['Écarts de clôture'] = (int) CashSession::query()->whereIn('agency_id', $ids)->where('closed_at', '<=', $until)->when($from, fn ($q) => $q->whereDate('closed_at', '>=', $from))->sum('variance');
        $sales = Payment::query()->where('status', 'confirmed')->where('confirmed_at', '<=', $until)
            ->whereHas('reservation', fn ($q) => $q->whereIn('selling_agency_id', $ids)->whereIn('channel', ['counter', 'onboard']))
            ->with(['reservation.sellingAgency', 'reservation.tickets.reservationPassenger', 'onboardReceivable.allocations.remittance', 'onboardReceivable.departure', 'verifier', 'cashSession']);
        foreach ($sales->lazyById(250) as $payment) {
            $reservation = $payment->reservation;
            if (! $reservation) {
                continue;
            }
            $snapshot = $payment->seller_snapshot;
            $seller = $snapshot['uuid'] ?? $payment->verifier->uuid ?? '';
            $agency = $reservation->sellingAgency;
            $key = $agency?->uuid.'/'.$seller;
            $support = $payment->sale_support;
            $channel = $reservation->channel->value;
            if (! $this->matches($filters, $seller, $support, $channel)) {
                continue;
            }
            $date = $payment->confirmed_at?->toDateTimeString() ?? '';
            $inPeriod = $date >= $from;
            $amount = (int) $payment->amount;
            $tickets = $reservation->tickets;
            $debt = $payment->onboardReceivable;
            $cash = $debt?->kind->value === 'cash_due';
            $paid = 0;
            $pending = 0;
            foreach ($debt->allocations ?? [] as $allocation) {
                $r = $allocation->remittance;
                if (! $r || $r->created_at > $until) {
                    continue;
                }
                if ($r->receiver_confirmed_at && $r->receiver_confirmed_at <= $until) {
                    $paid += (int) $allocation->amount;
                } elseif ($r->status->value !== 'rejected' || $r->updated_at > $until) {
                    $pending += (int) $allocation->amount;
                }
            }
            $due = $cash ? $amount - $paid : 0;
            $state = $debt ? ($cash ? ($due === 0 ? 'settled' : ($paid > 0 ? 'partial' : 'due')) : ($debt->verified_at && $debt->verified_at <= $until ? $debt->verification_status?->value : 'pending')) : 'posted';
            $row = ['uuid' => $debt->uuid ?? $payment->uuid, 'date' => $date, 'nature' => $debt ? 'suivi' : 'mouvement', 'type' => $debt ? ($cash ? 'Espèces convoyeur' : 'MoMo convoyeur') : 'Vente guichet', 'channel' => $channel, 'support' => $support, 'terminal' => $snapshot['terminal'] ?? '', 'seller' => $seller, 'name' => $snapshot['name'] ?? $payment->verifier->name ?? '—', 'agency' => $snapshot['agency_name'] ?? $agency->name ?? '—', 'agencyUuid' => $agency?->uuid, 'amount' => $amount, 'status' => $state, 'method' => $payment->method?->value, 'reference' => $payment->provider_reference ?? $payment->uuid, 'operator' => $payment->mobile_money_network?->value, 'payment' => $payment->uuid, 'session' => $payment->cashSession?->uuid, 'departure' => $debt?->departure?->uuid, 'tickets' => $tickets->map(fn ($t) => trim($t->short_code.' '.$t->reservationPassenger?->first_name.' '.$t->reservationPassenger?->last_name))->implode(', '), 'count' => $tickets->count(), 'due' => $due, 'pending' => $pending, 'note' => $debt?->verification_note, 'remittances' => $debt?->allocations->pluck('remittance.uuid')->implode(', '), 'age' => $due ? (int) Carbon::parse($date)->diffInDays($until) : 0];
            if ($inPeriod) {
                $category = $debt ? 'Convoyeurs' : match ($support) {
                    'web' => 'Guichet Web','p501' => 'Guichet P501',default => 'Guichet historique'
                };
                $totals[$category] = ($totals[$category] ?? 0) + $amount;
                $totals['Billets'] += $tickets->count();
                $totals['Espèces collectées'] += $cash ? $amount : 0;
                if ($payment->cash_session_id && $payment->method === PaymentMethod::Cash) {
                    $totals['Entrées'] += $amount;
                }
                $rows[] = $row;
            }
            if (! $debt) {
                continue;
            }
            $totals['Espèces dues'] += $due;
            $totals['En attente'] += $pending;
            $totals['MoMo à vérifier'] += $state === 'pending' ? $amount : 0;
            $totals['MoMo rejeté'] += $state === 'rejected' ? $amount : 0;
            if (! $inPeriod && ($due > 0 || in_array($state, ['pending', 'rejected'], true))) {
                $rows[] = ['opening' => true] + $row;
            }
            $people[$key] ??= ['uuid' => $seller, 'seller' => $seller, 'name' => $row['name'], 'agency' => $row['agency'], 'agencyUuid' => $row['agencyUuid'], 'amount' => 0, 'count' => 0, 'due' => 0, 'pending' => 0, 'momo' => 0, 'type' => 'Convoyeur'];
            $people[$key]['due'] += $due;
            $people[$key]['pending'] += $pending;
            $people[$key]['momo'] += $state === 'pending' ? $amount : 0;
            if ($inPeriod) {
                $people[$key]['amount'] += $amount;
                $people[$key]['count'] += $tickets->count();
            }
        }
        $remittances = OnboardRemittance::query()->whereIn('agency_id', $ids)->where('created_at', '<=', $until)->with(['conductor', 'agency', 'declarer']);
        foreach ($remittances->lazyById() as $r) {
            $seller = $r->conductor->uuid ?? '';
            $key = $r->agency?->uuid.'/'.$seller;
            if (! $this->matches($filters, $seller, 'unknown', 'onboard', true)) {
                continue;
            }
            $confirmed = $r->conductor_confirmed_at && $r->conductor_confirmed_at <= $until;
            $state = match (true) {
                $r->receiver_confirmed_at !== null && $r->receiver_confirmed_at <= $until => 'confirmed',$r->status->value === 'rejected' && $r->updated_at <= $until => 'rejected',$confirmed => 'attested',default => 'declared'
            };
            $row = ['uuid' => $r->uuid, 'type' => 'Reversement convoyeur', 'nature' => 'suivi', 'channel' => 'onboard', 'support' => 'unknown', 'seller' => $seller, 'agency' => $r->agency?->name, 'agencyUuid' => $r->agency?->uuid, 'name' => $r->conductor?->name, 'author' => $r->declarer?->name, 'amount' => (int) $r->amount, 'status' => $state, 'note' => $r->rejection_reason, 'reference' => $r->reference ?? $r->uuid, 'date' => $r->created_at?->toDateTimeString(), 'confirmed' => $confirmed ? $r->conductor_confirmed_at?->toDateTimeString() : null, 'due' => $people[$key]['due'] ?? 0];
            if ($row['date'] >= $from || in_array($state, ['declared', 'attested'], true)) {
                $rows[] = ['opening' => $row['date'] < $from] + $row;
            }
            if ($confirmed && $row['confirmed'] >= $from) {
                $rows[] = ['date' => $row['confirmed'], 'type' => 'Confirmation convoyeur', 'author' => $row['name']] + $row;
            }
        }
        $movements = CashMovement::query()->whereHas('cashRegister', fn ($q) => $q->whereIn('agency_id', $ids))->whereNotIn('type', ['counter_sale_cash', 'counter_sale_mobile_money'])->where('occurred_at', '<=', $until)->when($from, fn ($q) => $q->whereDate('occurred_at', '>=', $from))->with(['cashRegister.agency', 'creator', 'cashSession', 'remittance.conductor']);
        foreach ($movements->lazyById() as $m) {
            $r = $m->remittance;
            $seller = $r->conductor->uuid ?? $m->creator->uuid ?? '';
            $channel = $r ? 'onboard' : 'ops';
            if (! $this->matches($filters, $seller, 'unknown', $channel)) {
                continue;
            }
            $amount = (int) $m->amount;
            if (in_array($m->status->value, ['posted', 'approved'], true)) {
                $totals[$m->direction->value === 'in' ? 'Entrées' : 'Sorties'] += $amount;
                if ($r) {
                    $totals['Réceptionné'] += $amount;
                }
            }
            $rows[] = ['uuid' => $m->uuid, 'date' => $m->occurred_at?->toDateTimeString(), 'nature' => 'mouvement', 'type' => $r ? 'Réception espèces convoyeur' : $m->type, 'channel' => $channel, 'support' => 'unknown', 'seller' => $seller, 'name' => $r->conductor->name ?? $m->creator->name ?? '—', 'author' => $m->creator?->name, 'agency' => $m->cashRegister?->agency?->name, 'agencyUuid' => $m->cashRegister?->agency?->uuid, 'amount' => $m->direction->value === 'in' ? $amount : -$amount, 'status' => $m->status->value, 'reference' => $r->uuid ?? $m->reference ?? $m->uuid, 'session' => $m->cashSession?->uuid];
        }

        return ['agencies' => $agencies->map(fn ($a) => ['uuid' => $a->uuid, 'name' => $a->name])->values(), 'people' => array_values($people), 'totals' => $totals, 'rows' => collect($rows)->sortByDesc('date')->values()->all()];
    }

    /** @param array<string,string> $filters */
    private function matches(array $filters, string $seller, string $support, string $channel, bool $remittance = false): bool
    {
        return (empty($filters['seller']) || $filters['seller'] === $seller) && ($remittance || empty($filters['support']) || $filters['support'] === $support) && (empty($filters['channel']) || $filters['channel'] === $channel);
    }
}
