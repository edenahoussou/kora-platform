<?php

namespace App\Modules\Cash\Actions;

use App\Models\User;
use App\Modules\Cash\Data\CashLedgerKind;
use App\Modules\Cash\Data\CashLedgerStatus;
use App\Modules\Cash\Data\CashMovementDirection;
use App\Modules\Cash\Data\CashMovementStatus;
use App\Modules\Cash\Data\CashRegisterStatus;
use App\Modules\Cash\Data\CashSessionStatus;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Cash\Services\CashRegisterBalance;
use App\Modules\Payments\Models\PaymentRefund;

class TicketRefundCashAction
{
    public function __construct(private readonly CashRegisterBalance $balance) {}

    public function availableLedger(User $actor, int $amount): ?CashLedger
    {
        $session = CashSession::query()->where('agent_id', $actor->getKey())
            ->where('agency_id', $actor->agency_id)->whereDate('business_date', today())
            ->where('status', CashSessionStatus::Open)->lockForUpdate()->first();
        $register = $session?->cashRegister()->where('agency_id', $actor->agency_id)
            ->where('status', CashRegisterStatus::Active)->lockForUpdate()->first();
        $ledger = $session?->ledgers()->where('kind', CashLedgerKind::Cash)
            ->where('status', CashLedgerStatus::Open)->lockForUpdate()->first();
        if (! $ledger || ! $register || $ledger->expected_balance < $amount || $this->balance->available($register) < $amount) {
            return null;
        }

        $ledger->setRelation('cashSession', $session);
        $session->setRelation('cashRegister', $register);

        return $ledger;
    }

    public function post(CashLedger $ledger, PaymentRefund $refund, User $actor, string $payerName): CashMovement
    {
        $session = $ledger->cashSession;
        $movement = CashMovement::query()->create([
            'cash_session_id' => $session->getKey(),
            'cash_ledger_id' => $ledger->getKey(),
            'cash_register_id' => $session->cash_register_id,
            'source_type' => $refund->getMorphClass(),
            'source_id' => $refund->getKey(),
            'type' => 'ticket_refund_cash',
            'direction' => CashMovementDirection::Out,
            'status' => CashMovementStatus::Posted,
            'amount' => $refund->amount,
            'currency' => $refund->currency,
            'reference' => $refund->reference,
            'destination_label' => $payerName,
            'destination_reference' => $refund->reference,
            'description' => 'Remboursement billet '.$refund->reference,
            'created_by' => $actor->getKey(),
            'occurred_at' => now(),
        ]);
        $ledger->decrement('expected_balance', $refund->amount);
        $session->update(['expected_balance' => $ledger->expected_balance]);

        return $movement;
    }
}
