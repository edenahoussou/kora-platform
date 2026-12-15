<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Booking\Services\SaleOrigin;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\Notifications\Services\OpsNotifier;
use App\Modules\Payments\Actions\RecordCounterSalePaymentAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConfirmOnboardRemittanceAction
{
    public function __construct(private OpsNotifier $notifier) {}

    /**
     * @return array{remittance: OnboardRemittance, side: string, settled: bool}
     *
     * @throws ValidationException
     */
    public function execute(User $actor, OnboardRemittance $remittance, ?int $confirmedAmount, ?string $note): array
    {
        $result = DB::transaction(function () use ($actor, $remittance, $confirmedAmount, $note): array {
            $remittance = OnboardRemittance::query()
                ->whereKey($remittance->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // L'identité est contrôlée avant l'état : un tiers ne doit pas
            // apprendre, via un 422, qu'une remise a été rejetée ou confirmée.
            $side = $this->sideOf($actor, $remittance);

            if ($side === null) {
                abort(403, 'Seuls le convoyeur concerné et son agence peuvent confirmer ce reversement convoyeur.');
            }

            if ($remittance->status === OnboardRemittanceStatus::Rejected) {
                throw ValidationException::withMessages([
                    'remittance' => 'Ce reversement convoyeur a été rejeté : il ne peut plus être confirmé.',
                ]);
            }

            if ($remittance->status === OnboardRemittanceStatus::Confirmed) {
                return [
                    'remittance' => $remittance,
                    'side' => $side,
                    'settled' => true,
                ];
            }

            if ($confirmedAmount !== null && $confirmedAmount !== (int) $remittance->amount) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant confirmé ({$confirmedAmount}) ne correspond pas au montant déclaré ({$remittance->amount}). Signalez l'écart plutôt que de confirmer.",
                ]);
            }

            if ($side === 'receiver' && $remittance->conductor_confirmed_at === null) {
                throw ValidationException::withMessages(['remittance' => 'Le convoyeur doit confirmer en premier.']);
            }
            if ($remittance->receiver_confirmed_at !== null) {
                throw ValidationException::withMessages(['remittance' => 'Ancienne confirmation à régulariser.']);
            }
            $timestamp = now();

            if ($side === 'conductor' && $remittance->conductor_confirmed_at === null) {
                $remittance->forceFill([
                    'conductor_confirmed_at' => $timestamp,
                    'conductor_confirmed_by' => $actor->getKey(),
                ]);
            }

            if ($side === 'receiver' && $remittance->receiver_confirmed_at === null) {
                $remittance->forceFill([
                    'receiver_confirmed_at' => $timestamp,
                    'receiver_confirmed_by' => $actor->getKey(),
                ]);
            }

            $awaitsConductor = $remittance->conductor_confirmed_at === null;
            $awaitsReceiver = $remittance->receiver_confirmed_at === null;

            $settled = ! $awaitsConductor && ! $awaitsReceiver;

            $remittance->status = $settled
                ? OnboardRemittanceStatus::Confirmed
                : OnboardRemittanceStatus::Declared;

            $remittance->save();

            if ($settled) {
                $this->creditCash($actor, $remittance);
                $this->settleReceivables($remittance);
            }

            activity('onboard-sales')
                ->event($settled ? 'remittance_confirmed' : 'remittance_partially_confirmed')
                ->performedOn($remittance)
                ->causedBy($actor)
                ->withProperties([
                    'remittance_uuid' => $remittance->uuid,
                    'side' => $side, 'agency_uuid' => $remittance->agency?->uuid, 'support' => SaleOrigin::current()['sale_support'], 'terminal' => request()->attributes->get('terminal')?->serial_number,
                    'amount' => (int) $remittance->amount,
                    'holder_type' => $remittance->holder_type->value,
                    'note' => $note,
                    'settled' => $settled,
                ])
                ->log($settled ? 'onboard_sale.remittance.confirmed' : 'onboard_sale.remittance.partially_confirmed');

            return [
                'remittance' => $remittance->refresh(),
                'side' => $side,
                'settled' => $settled,
            ];
        });

        if ($result['side'] === 'conductor' && $result['settled'] === false) {
            $this->notifier->onboardRemittanceConductorConfirmed($result['remittance']);
        }

        return $result;
    }

    /**
     * Recalcule le statut des créances couvertes : c'est ici, et seulement
     * ici, que la dette s'éteint réellement.
     */
    private function settleReceivables(OnboardRemittance $remittance): void
    {
        $receivableIds = $remittance->allocations()->pluck('receivable_id')->unique();

        OnboardReceivable::query()
            ->whereIn('id', $receivableIds)
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()
            ->get()
            ->each(function (OnboardReceivable $receivable): void {
                if ($receivable->status === OnboardReceivableStatus::Settled) {
                    return;
                }

                $receivable->update([
                    'status' => $receivable->outstandingAmount() === 0
                        ? OnboardReceivableStatus::Settled
                        : OnboardReceivableStatus::PartiallyRemitted,
                ]);
            });
    }

    /**
     * Côté que représente l'appelant, ou null s'il n'est pas partie prenante.
     */
    private function sideOf(User $actor, OnboardRemittance $remittance): ?string
    {
        if ((int) $remittance->conductor_user_id === (int) $actor->getKey()) {
            return 'conductor';
        }

        if (! $actor->hasRole('agency_manager') || ! $actor->can('onboard-receivables.receive-cash') || ! $actor->can('onboard-receivables.manage')) {
            return null;
        }

        if ($remittance->agency_id === null) {
            return null;
        }

        return (int) $actor->agency_id === (int) $remittance->agency_id ? 'receiver' : null;
    }

    private function creditCash(User $actor, OnboardRemittance $remittance): void
    {
        $session = app(RecordCounterSalePaymentAction::class)->openCashSession($actor);
        $ledger = $session->ledgers()->where('kind', 'cash')->where('status', 'open')->lockForUpdate()->first();
        $amount = (int) $remittance->amount;
        if (! $ledger || ! $session->cash_register_id || ! $session->cashRegister()->where('agency_id', $actor->agency_id)->where('status', 'active')->exists() || $remittance->currency !== 'XOF' || $amount <= 0 || (int) $remittance->allocations()->sum('amount') !== $amount) {
            throw ValidationException::withMessages(['remittance' => 'Caisse espèces ou affectations invalides.']);
        }
        CashMovement::query()->create([
            'cash_session_id' => $session->id, 'cash_register_id' => $session->cash_register_id, 'cash_ledger_id' => $ledger->id,
            'onboard_remittance_id' => $remittance->id, 'source_type' => OnboardRemittance::class, 'source_id' => $remittance->id,
            'type' => 'onboard_remittance_in', 'direction' => 'in', 'status' => 'posted', 'amount' => $amount, 'currency' => $remittance->currency,
            'description' => 'Reversement convoyeur '.$remittance->uuid, 'created_by' => $actor->id, 'occurred_at' => now(),
        ]);
        $ledger->increment('expected_balance', $amount);
        $session->increment('total_cash', $amount);
        $session->increment('expected_balance', $amount);
    }
}
