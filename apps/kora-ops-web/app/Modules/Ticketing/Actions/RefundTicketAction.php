<?php

namespace App\Modules\Ticketing\Actions;

use App\Models\User;
use App\Modules\Booking\Actions\CancelReservationAction;
use App\Modules\Booking\Data\PayerType;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Cash\Actions\TicketRefundCashAction;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\CompanyAccounts\Services\CompanyCreditService;
use App\Modules\KoraPoints\Models\KoraPointSale;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentRefundDestination;
use App\Modules\Payments\Data\PaymentRefundStatus;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Actions\ApplyLoyaltyCorrectionAction;
use App\Modules\Wallet\Actions\RouteRefundToWalletAction;
use App\Modules\Wallet\Data\WalletHoldStatus;
use App\Modules\Wallet\Data\WalletPurchaseFunding;
use App\Modules\Wallet\Models\WalletHold;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

class RefundTicketAction
{
    public function __construct(
        private readonly CancelReservationAction $cancellation,
        private readonly ResolveTicketAmountAction $amount,
        private readonly RouteRefundToWalletAction $wallet,
        private readonly ApplyLoyaltyCorrectionAction $loyalty,
        private readonly TicketRefundCashAction $cash,
        private readonly CompanyCreditService $companyCredit,
        private readonly TicketRefundFiscalAction $fiscal,
    ) {}

    /** @param array<string,mixed>|null $input
     * @return array<string,mixed> */
    public function execute(Ticket $ticket, User $actor, ?array $input = null): array
    {
        Gate::forUser($actor)->authorize('view', $ticket);
        Gate::forUser($actor)->authorize('refund', $ticket);

        try {
            return DB::transaction(function () use ($ticket, $actor, $input) {
                $context = $this->context($ticket, $actor);
                $preview = $this->preview($context, $actor);
                if ($input === null) {
                    return $preview;
                }

                $this->validateInput($input, $preview);
                $refund = $this->settle($context, $actor, $input, (string) $preview['payer']);
                $this->loyalty->handle($context['reservation'], $context['amount'], $context['passenger'], $refund);
                $this->cancellation->releasePassenger($context['reservation'], $context['passenger'], $context['amount']);
                activity()->performedOn($context['ticket'])->causedBy($actor)->withProperties([
                    'reference' => $refund->reference,
                    'amount' => $context['amount'],
                    'destination' => $input['destination'],
                    'reason' => $input['reason'],
                ])->log('ticket_refunded');
                DB::afterCommit(function () use ($refund, $actor): void {
                    try {
                        $this->fiscal->execute($refund, $actor);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });

                return [
                    'reference' => $refund->reference,
                    'destination' => $input['destination'],
                    'date' => $refund->completed_at->format('d/m/Y H:i'),
                ];
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains($exception->getMessage(), 'refund_provider_reference_unique')
                || str_contains($exception->getMessage(), 'payment_refunds.external_provider')) {
                abort(409, 'Cette référence fournisseur est déjà enregistrée. Aucun nouveau versement.');
            }
            abort(409, 'Ce billet est déjà en cours de remboursement. Aucun nouveau versement.');
        }
    }

    /** @return array{reservation:Reservation,passenger:ReservationPassenger,ticket:Ticket,payment:Payment,refunds:Collection<int,PaymentRefund>,amount:int} */
    private function context(Ticket $ticket, User $actor): array
    {
        $reservation = $ticket->reservation()->lockForUpdate()->firstOrFail();
        $passenger = $reservation->passengers()->lockForUpdate()->findOrFail($ticket->reservation_passenger_id);
        $tickets = $reservation->tickets()->where('reservation_passenger_id', $passenger->getKey())->lockForUpdate()->get();
        abort_unless($tickets->count() === 1 && $tickets->first()->is($ticket), 409, 'Le lien entre le billet et le voyageur est ambigu.');

        $current = $tickets->first();
        $current->setRelation('reservation', $reservation)->setRelation('reservationPassenger', $passenger);
        Gate::forUser($actor)->authorize('refund', $current);
        abort_if($reservation->origin_kora_point_id !== null
            || KoraPointSale::query()->where('reservation_id', $reservation->getKey())->exists(),
            403, 'Cette vente relève du circuit KORA POINT.');
        $this->assertRefundable($current, $reservation, $passenger);

        $payments = $reservation->payments()->where('status', PaymentStatus::Confirmed)->lockForUpdate()->get();
        abort_unless($payments->count() === 1, 409, 'Impossible d’identifier un paiement confirmé unique.');
        $payment = $payments->first();
        $amount = $this->amount->execute($current);
        $refunds = $payment->refunds()->lockForUpdate()->get();
        $completed = $refunds->filter(fn (PaymentRefund $refund): bool => $refund->status === PaymentRefundStatus::Completed)->values();
        abort_if($refunds->contains('reservation_passenger_id', $passenger->getKey())
            || $refunds->contains(fn (PaymentRefund $refund): bool => $refund->status === PaymentRefundStatus::Pending)
            || $amount <= 0
            || $payment->currency !== $reservation->currency
            || $amount > $payment->amount - $completed->sum('amount'),
            409, 'Montant individuel indisponible ou paiement déjà remboursé.');
        abort_unless($this->payerMatchesPayment($reservation, $payment), 409, 'Le payeur du règlement ne correspond pas à cette réservation.');

        return [
            'reservation' => $reservation,
            'passenger' => $passenger,
            'ticket' => $current,
            'payment' => $payment,
            'refunds' => $completed,
            'amount' => $amount,
        ];
    }

    private function assertRefundable(Ticket $ticket, Reservation $reservation, ReservationPassenger $passenger): void
    {
        abort_unless($ticket->status === TicketStatus::Issued
            && $passenger->status === 'active'
            && in_array($reservation->status, [ReservationStatus::Ticketed, ReservationStatus::Paid], true),
            409, 'Ce billet ne peut plus être annulé. Vérifiez sa fiche avant tout versement.');
        $this->cancellation->assertCancellationOpen($reservation, $passenger);
        abort_if($passenger->segments()->whereNotIn('status', [
            ReservationSegmentStatus::Paid->value,
            ReservationSegmentStatus::Ticketed->value,
        ])->exists(), 409, 'Un trajet de ce billet n’est plus actif.');
    }

    private function payerMatchesPayment(Reservation $reservation, Payment $payment): bool
    {
        if ($reservation->payer_type === PayerType::Company) {
            return $reservation->company_account_id !== null && $payment->method === PaymentMethod::CompanyCredit;
        }

        return $reservation->company_account_id === null && $payment->method !== PaymentMethod::CompanyCredit;
    }

    /** @param array{reservation:Reservation,passenger:ReservationPassenger,ticket:Ticket,payment:Payment,refunds:Collection<int,PaymentRefund>,amount:int} $context
     * @return array<string,mixed> */
    private function preview(array $context, User $actor): array
    {
        $reservation = $context['reservation'];
        $payment = $context['payment'];
        $hold = WalletHold::query()->where('payment_id', $payment->getKey())
            ->where('status', WalletHoldStatus::Captured)->lockForUpdate()->first();
        $payer = $hold?->wallet->user ?? $reservation->payer;
        $isCompany = $reservation->payer_type === PayerType::Company;
        $payerName = $isCompany
            ? $reservation->companyAccount?->name
            : ($payer?->name ?: ($payment->payer_name ?: ($reservation->payer_snapshot['display_name'] ?? null)));
        $ledger = $isCompany ? null : $this->cashLedger($context['ticket'], $payment, $actor, $context['amount']);
        $options = $this->options($context, $actor, $payer, $payerName, $ledger);
        abort_if($options === [], 409, 'Aucun mode disponible. Vérifiez le payeur, vos droits et le solde de votre caisse ouverte.');

        $preview = [
            'payer' => $payerName ?: 'Payeur du règlement initial',
            'payerPhone' => $isCompany
                ? $reservation->companyAccount?->phone
                : ($payer?->phone ?: ($payment->payer_phone ?: ($reservation->payer_snapshot['phone'] ?? null))),
            'payerEmail' => $isCompany
                ? $reservation->companyAccount?->email
                : ($payer?->email ?: ($reservation->payer_snapshot['email'] ?? null)),
            'amount' => $context['amount'],
            'currency' => $payment->currency,
            'options' => $options,
            'wallet' => $isCompany ? ['points' => 0, 'cash' => 0] : $this->wallet->split($payment, $context['amount'], $context['refunds']),
            'register' => $ledger?->cashSession->cashRegister->label,
            'company' => $reservation->companyAccount?->name,
            'provider' => $payment->provider,
            'paymentReference' => $payment->provider_reference ?? $payment->provider_transaction_id,
        ];
        $preview['quote'] = hash('sha256', json_encode([
            $preview,
            $context['ticket']->uuid,
            $context['passenger']->uuid,
            $payer?->uuid,
            $payment->uuid,
            $ledger?->uuid,
            $actor->uuid,
            $context['passenger']->segments()->orderBy('id')->get(['departure_id', 'seat_id'])->toArray(),
        ], JSON_THROW_ON_ERROR));

        return $preview;
    }

    /** @param array{reservation:Reservation,payment:Payment} $context
     * @return list<string> */
    private function options(array $context, User $actor, ?User $payer, ?string $payerName, ?CashLedger $ledger): array
    {
        $reservation = $context['reservation'];
        $payment = $context['payment'];
        if ($reservation->payer_type === PayerType::Company) {
            return $actor->can('tickets.refund-company') ? [PaymentRefundDestination::CompanyCredit->value] : [];
        }

        $options = [];
        if ($payer !== null && $actor->can('tickets.refund-wallet')) {
            $options[] = PaymentRefundDestination::WalletCash->value;
        }
        if ($ledger !== null && filled($payerName)) {
            $options[] = PaymentRefundDestination::AgencyCash->value;
        }
        if ($this->canRecordExternal($reservation, $payment, $actor)) {
            $options[] = PaymentRefundDestination::ProviderExternal->value;
        }

        return $options;
    }

    private function canRecordExternal(Reservation $reservation, Payment $payment, User $actor): bool
    {
        $funding = WalletPurchaseFunding::fromPayment($payment);

        return $actor->agency_id === null
            && $actor->can('tickets.refund-external')
            && in_array($reservation->channel, [ReservationChannel::Online, ReservationChannel::Mobile], true)
            && in_array($payment->method, [PaymentMethod::Card, PaymentMethod::MobileMoney], true)
            && ! $funding->points
            && ! $funding->walletCash
            && filled($payment->provider)
            && filled($payment->provider_reference ?? $payment->provider_transaction_id);
    }

    private function cashLedger(Ticket $ticket, Payment $payment, User $actor, int $amount): ?CashLedger
    {
        if (! $actor->agency_id
            || $actor->agency_id !== $ticket->reservation->selling_agency_id
            || $ticket->reservation->channel !== ReservationChannel::Counter
            || ! $actor->can('tickets.refund-cash')
            || $payment->method !== PaymentMethod::Cash
            || $payment->currency !== 'XOF'
            || $payment->wallet_funding) {
            return null;
        }

        return $this->cash->availableLedger($actor, $amount);
    }

    /** @param array<string,mixed> $input
     * @param array<string,mixed> $preview */
    private function validateInput(array $input, array $preview): void
    {
        abort_unless(in_array($input['destination'], $preview['options'], true), 403, 'Ce mode de remboursement n’est pas disponible.');
        abort_unless(hash_equals($preview['quote'], $input['quote']), 409, 'Le billet ou la caisse a changé. Rouvrez la fiche.');
    }

    /** @param array{reservation:Reservation,passenger:ReservationPassenger,ticket:Ticket,payment:Payment,amount:int} $context
     * @param array<string,mixed> $input */
    private function settle(array $context, User $actor, array $input, string $payerName): PaymentRefund
    {
        $destination = PaymentRefundDestination::from($input['destination']);
        $external = $destination === PaymentRefundDestination::ProviderExternal;
        $key = 'reservation:'.$context['reservation']->uuid.':passenger:'.$context['passenger']->uuid;
        $metadata = [
            'source' => 'ticket_refund',
            'ticket_uuid' => $context['ticket']->uuid,
            'actor_uuid' => $actor->uuid,
            'reason' => $input['reason'],
            'comment' => $input['comment'] ?? null,
            'attested' => $external,
        ];
        $refund = PaymentRefund::withoutEvents(fn (): PaymentRefund => PaymentRefund::query()->create([
            'uuid' => (string) Str::uuid(),
            'reservation_id' => $context['reservation']->getKey(),
            'reservation_passenger_id' => $context['passenger']->getKey(),
            'payment_id' => $context['payment']->getKey(),
            'amount' => $context['amount'],
            'currency' => $context['payment']->currency,
            'status' => PaymentRefundStatus::Pending,
            'destination' => $destination,
            'metadata' => $metadata,
            'reference' => 'REF-'.strtoupper(substr(hash('sha256', $key), 0, 20)),
            'idempotency_key' => $key,
            'external_provider' => $external ? strtolower((string) $context['payment']->provider) : null,
            'external_reference' => $external ? mb_strtoupper(trim((string) $input['reference'])) : null,
        ]));

        if ($destination === PaymentRefundDestination::WalletCash) {
            $credit = $this->wallet->handle($context['reservation'], $context['payment'], $context['amount'], $refund->reference);
            abort_if($credit === null || $context['amount'] !== $credit['cash'] + ($credit['points'] * max(1, $this->pointRate($context['payment']))),
                409, 'Le Wallet n’a pas pu être crédité du montant exact.');
            $metadata += [
                'wallet_uuid' => $credit['wallet']->uuid,
                'wallet_points' => $credit['points'],
                'wallet_cash' => $credit['cash'],
            ];
        } elseif ($destination === PaymentRefundDestination::AgencyCash) {
            $ledger = $this->cashLedger($context['ticket'], $context['payment'], $actor, $context['amount']);
            abort_unless($ledger !== null, 409, 'La caisse n’est plus disponible.');
            $movement = $this->cash->post($ledger, $refund, $actor, $payerName);
            $metadata += ['cash_movement_uuid' => $movement->uuid, 'session_uuid' => $ledger->cashSession->uuid];
        } elseif ($destination === PaymentRefundDestination::CompanyCredit) {
            $transaction = $this->companyCredit->refund($context['reservation'], $context['amount'], $context['payment'], 'ticket_refund');
            $metadata += ['company_credit_transaction_uuid' => $transaction->uuid];
        }

        $refund->update([
            'status' => PaymentRefundStatus::Completed,
            'completed_at' => now(),
            'metadata' => $metadata,
        ]);

        return $refund;
    }

    private function pointRate(Payment $payment): int
    {
        return WalletPurchaseFunding::fromPayment($payment)->pointRate;
    }
}
