<?php

namespace App\Modules\Ticketing\Actions;

use App\Models\User;
use App\Modules\Booking\Actions\CancelReservationAction;
use App\Modules\Booking\Data\PayerType;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\Booking\Services\CancellationWindow;
use App\Modules\KoraPoints\Models\KoraPointSale;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentRefundDestination;
use App\Modules\Payments\Data\PaymentRefundStatus;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Http\Requests\RefundTicketRequest;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Actions\ApplyLoyaltyCorrectionAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * Régularise une annulation constatée après le départ : déduction reconnue, aucun mouvement de trésorerie.
 */
class RegularizeTicketAction
{
    public function __construct(
        private readonly CancelReservationAction $cancellation,
        private readonly CancellationWindow $window,
        private readonly ApplyLoyaltyCorrectionAction $loyalty,
        private readonly TicketRefundFiscalAction $fiscal,
    ) {}

    /** @return array<string, mixed> */
    public function preview(Ticket $ticket, User $actor): array
    {
        return DB::transaction(fn (): array => $this->payload($this->context($ticket, $actor)));
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed> */
    public function execute(Ticket $ticket, User $actor, array $input, bool $requireQuote = true): array
    {
        try {
            return DB::transaction(function () use ($ticket, $actor, $input, $requireQuote): array {
                $context = $this->context($ticket, $actor);
                $this->validateInput($input, $context, $requireQuote);

                $refund = $this->record($context, $actor, $input);
                $this->loyalty->handle($context['reservation'], $context['amount'], $context['passenger'], $refund);
                $this->cancellation->releasePassenger(
                    $context['reservation'],
                    $context['passenger'],
                    $context['amount'],
                    TicketStatus::Cancelled,
                );

                activity()->performedOn($context['ticket'])->causedBy($actor)->withProperties([
                    'reference' => $refund->reference,
                    'amount' => $context['amount'],
                    'reason' => $input['reason'],
                    'real_cancelled_at' => $input['real_cancelled_at'],
                ])->log('ticket_regularized');

                DB::afterCommit(function () use ($refund, $actor): void {
                    try {
                        $this->fiscal->execute($refund, $actor);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });

                return [
                    'reference' => $refund->reference,
                    'amount' => $context['amount'],
                    'currency' => $context['payment']->currency,
                    'date' => $refund->completed_at?->format('d/m/Y H:i'),
                ];
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Ce billet a déjà été régularisé. Aucun nouveau versement.');
        }
    }

    /**
     * @return array{
     *     reservation: Reservation,
     *     passenger: ReservationPassenger,
     *     ticket: Ticket,
     *     payment: Payment,
     *     amount: int,
     *     daysSinceDeparture: int,
     *     quote: string
     * }
     */
    private function context(Ticket $ticket, User $actor): array
    {
        $reservation = $ticket->reservation()->lockForUpdate()->firstOrFail();
        $passenger = $reservation->passengers()->lockForUpdate()->findOrFail($ticket->reservation_passenger_id);
        $tickets = $reservation->tickets()->where('reservation_passenger_id', $passenger->getKey())->lockForUpdate()->get();
        abort_unless($tickets->count() === 1 && $tickets->first()->is($ticket), 409, 'Le lien entre le billet et le voyageur est ambigu.');

        $current = $tickets->first();
        $current->setRelation('reservation', $reservation)->setRelation('reservationPassenger', $passenger);
        Gate::forUser($actor)->authorize('regularize', $current);

        abort_if($reservation->origin_kora_point_id !== null
            || KoraPointSale::query()->where('reservation_id', $reservation->getKey())->exists(),
            403, 'Cette vente relève du circuit KORA POINT.');

        $segments = $passenger->segments()->orderBy('leg_order')->lockForUpdate()->get();
        $segments->loadMissing('departure');
        $this->assertRegularizable($current, $reservation, $passenger, $segments);

        $payments = $reservation->payments()->where('status', PaymentStatus::Confirmed)->lockForUpdate()->get();
        abort_unless($payments->count() === 1, 409, 'Impossible d’identifier un paiement confirmé unique.');
        $payment = $payments->first();

        $amount = $this->amount($reservation, $passenger);
        abort_if($amount <= 0, 409, 'Montant individuel indisponible pour ce billet.');

        $completed = $payment->refunds()->where('status', PaymentRefundStatus::Completed)->lockForUpdate()->get();
        abort_if($payment->currency !== $reservation->currency
            || $amount > (int) $payment->amount - (int) $completed->sum('amount'),
            409, 'Le paiement ne permet plus cette déduction.');
        abort_unless($this->payerMatchesPayment($reservation, $payment), 409, 'Le payeur du règlement ne correspond pas à cette réservation.');

        $departureAt = $segments->last()?->departure?->scheduledDepartureAt();
        $daysSinceDeparture = $departureAt === null ? 0 : max(0, (int) $departureAt->diffInDays(now()));

        return [
            'reservation' => $reservation,
            'passenger' => $passenger,
            'ticket' => $current,
            'payment' => $payment,
            'amount' => $amount,
            'daysSinceDeparture' => $daysSinceDeparture,
            'quote' => $this->quote($current, $passenger, $payment, $segments, $amount, $actor),
        ];
    }

    /** @param Collection<int, ReservationSegment> $segments */
    private function assertRegularizable(
        Ticket $ticket,
        Reservation $reservation,
        ReservationPassenger $passenger,
        Collection $segments,
    ): void {
        abort_unless($ticket->status === TicketStatus::Issued
            && $passenger->status === 'active'
            && in_array($reservation->status, [ReservationStatus::Ticketed, ReservationStatus::Paid], true),
            409, 'Ce billet ne peut plus être annulé. Vérifiez sa fiche avant tout versement.');

        abort_if($segments->isEmpty()
            || $segments->contains(fn ($segment): bool => $segment->departure === null)
            || $segments->contains(fn ($segment): bool => $segment->status === ReservationSegmentStatus::Boarded),
            409, 'Un trajet de ce billet n’est plus actif.');

        abort_if($segments->contains(fn ($segment): bool => ! in_array($segment->status, [
            ReservationSegmentStatus::Paid,
            ReservationSegmentStatus::Ticketed,
        ], true)), 409, 'Un trajet de ce billet n’est plus actif.');

        abort_if($this->window->isOpen($reservation, collect([$ticket]), $segments),
            409, 'Ce départ est encore annulable. Utilisez l’annulation normale.');
    }

    private function amount(Reservation $reservation, ReservationPassenger $passenger): int
    {
        $allocations = $reservation->total_snapshot['passenger_allocations'] ?? [];

        return (int) ($allocations[$passenger->passenger_index ?? 0] ?? 0);
    }

    private function payerMatchesPayment(Reservation $reservation, Payment $payment): bool
    {
        if ($reservation->payer_type === PayerType::Company) {
            return $reservation->company_account_id !== null && $payment->method === PaymentMethod::CompanyCredit;
        }

        return $reservation->company_account_id === null && $payment->method !== PaymentMethod::CompanyCredit;
    }

    /** @param Collection<int, ReservationSegment> $segments */
    private function quote(
        Ticket $ticket,
        ReservationPassenger $passenger,
        Payment $payment,
        Collection $segments,
        int $amount,
        User $actor,
    ): string {
        return hash('sha256', json_encode([
            $ticket->uuid,
            $passenger->uuid,
            $payment->uuid,
            $amount,
            $segments->map(fn ($segment): array => [$segment->departure_id, $segment->seat_id])->values()->all(),
            $actor->uuid,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function payload(array $context): array
    {
        $reservation = $context['reservation'];
        $payment = $context['payment'];
        $payer = $reservation->payer;
        $isCompany = $reservation->payer_type === PayerType::Company;
        $payerName = $isCompany
            ? $reservation->companyAccount?->name
            : ($payer?->name ?: ($payment->payer_name ?: ($reservation->payer_snapshot['display_name'] ?? null)));

        return [
            'ticketUuid' => $context['ticket']->uuid,
            'shortCode' => $context['ticket']->short_code,
            'passengerName' => trim($context['passenger']->first_name.' '.$context['passenger']->last_name),
            'payer' => $payerName ?: 'Payeur du règlement initial',
            'payerPhone' => $isCompany
                ? $reservation->companyAccount?->phone
                : ($payer?->phone ?: ($payment->payer_phone ?: ($reservation->payer_snapshot['phone'] ?? null))),
            'payerEmail' => $isCompany
                ? $reservation->companyAccount?->email
                : ($payer?->email ?: ($payment->payer_email ?: ($reservation->payer_snapshot['email'] ?? null))),
            'amount' => $context['amount'],
            'currency' => $payment->currency,
            'paymentMethod' => $payment->method->value,
            'paymentReference' => $payment->provider_reference ?? $payment->provider_transaction_id,
            'daysSinceDeparture' => $context['daysSinceDeparture'],
            'commentRequired' => $context['daysSinceDeparture'] > 30,
            'reasons' => RefundTicketRequest::REASONS,
            'quote' => $context['quote'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    private function validateInput(array $input, array $context, bool $requireQuote): void
    {
        if ($requireQuote) {
            abort_unless(hash_equals($context['quote'], (string) ($input['quote'] ?? '')), 409, 'Le billet a changé. Rouvrez la fiche.');
        }

        abort_unless(array_key_exists((string) ($input['reason'] ?? ''), RefundTicketRequest::REASONS), 422, 'Le motif est obligatoire.');
        abort_if(CarbonImmutable::parse((string) ($input['real_cancelled_at'] ?? ''))->isAfter(now()), 422, 'La date réelle ne peut pas être dans le futur.');
        abort_if($context['daysSinceDeparture'] > 30 && trim((string) ($input['comment'] ?? '')) === '', 422, 'Un commentaire est obligatoire au-delà de 30 jours.');
        abort_unless((bool) ($input['attested'] ?? false), 422, 'L’attestation du remboursement hors plateforme est obligatoire.');
    }

    /** @param array<string, mixed> $context
     *  @param array<string, mixed> $input */
    private function record(array $context, User $actor, array $input): PaymentRefund
    {
        $key = 'regularization:reservation:'.$context['reservation']->uuid.':passenger:'.$context['passenger']->uuid;

        return PaymentRefund::withoutEvents(fn (): PaymentRefund => PaymentRefund::query()->create([
            'uuid' => (string) Str::uuid(),
            'reservation_id' => $context['reservation']->getKey(),
            'reservation_passenger_id' => $context['passenger']->getKey(),
            'payment_id' => $context['payment']->getKey(),
            'amount' => $context['amount'],
            'currency' => $context['payment']->currency,
            'destination' => PaymentRefundDestination::OutOfBand,
            'status' => PaymentRefundStatus::Completed,
            'reference' => 'REG-'.strtoupper(substr(hash('sha256', $key), 0, 20)),
            'idempotency_key' => $key,
            'completed_at' => now(),
            'metadata' => [
                'source' => 'regularization',
                'ticket_uuid' => $context['ticket']->uuid,
                'actor_uuid' => $actor->uuid,
                'actor_name' => $actor->name,
                'reason' => $input['reason'],
                'comment' => trim((string) ($input['comment'] ?? '')) ?: null,
                'real_cancelled_at' => $input['real_cancelled_at'],
                'reference' => trim((string) ($input['reference'] ?? '')) ?: null,
                'attested' => true,
                'attested_at' => now()->toIso8601String(),
            ],
        ]));
    }
}
