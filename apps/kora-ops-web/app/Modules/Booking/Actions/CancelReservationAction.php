<?php

namespace App\Modules\Booking\Actions;

use App\Models\User;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\CompanyAccounts\Services\CompanyCreditService;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\KoraPoints\Models\KoraPointSale;
use App\Modules\Payments\Data\PaymentRefundDestination;
use App\Modules\Payments\Data\PaymentRefundStatus;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Actions\ApplyLoyaltyCorrectionAction;
use App\Modules\Wallet\Actions\RouteRefundToWalletAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CancelReservationAction
{
    public function __construct(
        private readonly CompanyCreditService $companyCredit,
        private readonly RouteRefundToWalletAction $routeRefundToWallet,
        private readonly ApplyLoyaltyCorrectionAction $applyLoyaltyCorrection,
    ) {}

    public function cancel(Reservation $reservation, User $actor, bool $pointRefund = false): Reservation
    {
        return DB::transaction(function () use ($reservation, $actor, $pointRefund): Reservation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
            $isPointRefund = $this->authorizeCancellation($locked, $actor, $pointRefund);
            if ($locked->status === ReservationStatus::Cancelled || $locked->status === ReservationStatus::Expired) {
                if ($isPointRefund && $locked->status === ReservationStatus::Cancelled) {
                    $paid = $locked->payments()->where('status', PaymentStatus::Confirmed->value)->latest('id')->first();
                    if ($paid !== null) {
                        $owed = max(0, (int) $paid->amount - (int) $paid->refunds()->whereNotIn('status', [PaymentRefundStatus::Failed->value])->sum('amount'));
                        if ($owed > 0) {
                            $refund = $this->recordRefund($locked, null, $paid, $owed, false);
                            if ($refund->wasRecentlyCreated) {
                                $this->settleWalletRefund($locked, $paid, $refund, $owed);
                            }
                        }
                    }
                }

                return $locked->load(['passengers', 'segments']);
            }

            if (! $isPointRefund) {
                $this->assertCancellationOpen($locked);
            }

            $payment = $locked->payments()->where('status', PaymentStatus::Confirmed->value)->latest('id')->first();
            $amount = (int) $locked->total_amount;
            if ($payment !== null) {
                $amount = max(0, (int) $payment->amount - (int) $payment->refunds()->whereNotIn('status', [PaymentRefundStatus::Failed->value])->sum('amount'));
            }
            $locked->passengers()->where('status', 'active')->update(['status' => 'cancelled']);
            $locked->segments()->whereIn('status', ReservationSegmentStatus::occupyingValues())->update([
                'status' => ReservationSegmentStatus::Cancelled,
                'released_at' => now(),
            ]);
            $locked->tickets()->whereIn('status', [TicketStatus::Issued->value, TicketStatus::Used->value])->update(['status' => TicketStatus::Refunded]);
            $locked->update(['status' => ReservationStatus::Cancelled, 'draft_data' => null]);

            if ($locked->company_account_id !== null && $payment !== null) {
                $refund = $this->recordRefund($locked, null, $payment, $amount, true);
                if ($refund->wasRecentlyCreated) {
                    $this->companyCredit->refund($locked, $amount, $payment);
                }
            } else {
                $this->companyCredit->release($locked);
                if ($payment !== null && $amount > 0) {
                    $refund = $this->recordRefund($locked, null, $payment, $amount, false);
                    if ($refund->wasRecentlyCreated) {
                        $this->settleWalletRefund($locked, $payment, $refund, $amount);
                    }
                }
            }

            activity()->performedOn($locked)->causedBy($actor)->withProperties(['amount' => $amount, 'scope' => 'reservation'])->log('reservation_cancelled');

            return $locked->fresh(['passengers', 'segments', 'tickets']);
        });
    }

    public function cancelPassenger(Reservation $reservation, ReservationPassenger $passenger, User $actor, bool $pointRefund = false): Reservation
    {
        return DB::transaction(function () use ($reservation, $passenger, $actor, $pointRefund): Reservation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
            $isPointRefund = $this->authorizeCancellation($locked, $actor, $pointRefund);
            $lockedPassenger = $locked->passengers()->whereKey($passenger->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedPassenger->status === 'cancelled') {
                return $locked->fresh(['passengers', 'segments', 'tickets']);
            }

            if (! $isPointRefund) {
                $this->assertCancellationOpen($locked, $lockedPassenger);
            }

            $allocations = $locked->total_snapshot['passenger_allocations'] ?? [];
            $refund = (int) ($allocations[$lockedPassenger->passenger_index ?? 0] ?? 0);
            $payment = $locked->payments()->where('status', PaymentStatus::Confirmed->value)->latest('id')->first();
            $this->releasePassenger($locked, $lockedPassenger, $refund);
            $lockedPassenger->loadMissing('reservation');

            if ($locked->company_account_id !== null && $payment !== null && $refund > 0) {
                $refundRecord = $this->recordRefund($locked, $lockedPassenger, $payment, $refund, true);
                if ($refundRecord->wasRecentlyCreated) {
                    $this->companyCredit->refund($locked, $refund, $payment);
                }
            } elseif ($payment !== null && $refund > 0) {
                $refundRecord = $this->recordRefund($locked, $lockedPassenger, $payment, $refund, false);
                if ($refundRecord->wasRecentlyCreated) {
                    $this->settleWalletRefund($locked, $payment, $refundRecord, $refund, $lockedPassenger);
                }
            }

            activity()->performedOn($locked)->causedBy($actor)->withProperties(['amount' => $refund, 'scope' => 'passenger', 'passenger_uuid' => $lockedPassenger->uuid])->log('reservation_passenger_cancelled');

            return $locked->fresh(['passengers', 'segments', 'tickets']);
        });
    }

    /** Caller owns the reservation and passenger locks and has authorized the cancellation. */
    public function releasePassenger(Reservation $reservation, ReservationPassenger $passenger, int $amount): void
    {
        $passenger->update(['status' => 'cancelled', 'refunded_amount' => $amount]);
        $passenger->segments()->whereIn('status', ReservationSegmentStatus::occupyingValues())->update([
            'status' => ReservationSegmentStatus::Cancelled,
            'released_at' => now(),
        ]);
        $reservation->tickets()->where('reservation_passenger_id', $passenger->getKey())
            ->whereIn('status', [TicketStatus::Issued->value, TicketStatus::Used->value])->update(['status' => TicketStatus::Refunded]);
        if (! $reservation->passengers()->where('status', 'active')->exists()) {
            $reservation->update(['status' => ReservationStatus::Cancelled]);
        }
    }

    /**
     * Un départ annulé par KORA reste remboursable, même après l'ouverture de l'embarquement.
     * Un billet utilisé ou un tronçon embarqué ferme l'annulation dans tous les cas.
     */
    public function assertCancellationOpen(Reservation $reservation, ?ReservationPassenger $passenger = null): void
    {
        $message = 'L’annulation de ce trajet n’est plus disponible.';
        abort_if($reservation->status === ReservationStatus::Boarded, 409, $message);

        $tickets = $reservation->tickets();
        $segments = $reservation->segments();
        if ($passenger !== null) {
            $tickets->where('reservation_passenger_id', $passenger->getKey());
            $segments->where('reservation_passenger_id', $passenger->getKey());
        }

        $lockedTickets = $tickets->orderBy('id')->lockForUpdate()->get();
        abort_if($lockedTickets->contains(fn (Ticket $ticket): bool => $ticket->status === TicketStatus::Used), 409, $message);

        $legs = $segments->orderBy('id')->lockForUpdate()->get();
        abort_if($legs->isEmpty() || $legs->contains(fn (ReservationSegment $segment): bool => $segment->status === ReservationSegmentStatus::Boarded), 409, $message);

        $ids = $legs->pluck('departure_id')->unique()->values();
        $departures = Departure::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        abort_if($departures->count() !== $ids->count(), 409, $message);

        $now = now();
        foreach ($departures as $departure) {
            if ($departure->status === DepartureStatus::Cancelled) {
                continue;
            }

            abort_if(
                $departure->status !== DepartureStatus::Scheduled
                || $departure->boarding_started_at !== null
                || $departure->departed_at !== null
                || $departure->arrived_at !== null
                || $departure->scheduledDepartureAt()->lte($now),
                409, $message,
            );
        }
    }

    private function recordRefund(
        Reservation $reservation,
        ?ReservationPassenger $passenger,
        Payment $payment,
        int $amount,
        bool $companyCredit,
    ): PaymentRefund {
        $scope = $passenger === null ? 'full' : 'passenger:'.$passenger->uuid;
        $idempotencyKey = 'reservation:'.$reservation->uuid.':'.$scope;

        return PaymentRefund::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'reservation_id' => $reservation->getKey(),
                'reservation_passenger_id' => $passenger?->getKey(),
                'payment_id' => $payment->getKey(),
                'amount' => $amount,
                'currency' => $reservation->currency,
                'destination' => $companyCredit ? PaymentRefundDestination::CompanyCredit : (KoraPointSale::query()->where('reservation_id', $reservation->getKey())->exists() ? PaymentRefundDestination::PartnerManual : PaymentRefundDestination::WalletCash),
                'status' => $companyCredit ? PaymentRefundStatus::Completed : PaymentRefundStatus::Pending,
                'completed_at' => $companyCredit ? now() : null,
                'reference' => 'REF-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 20)),
                'metadata' => ['source' => 'reservation_cancellation'],
            ],
        );
    }

    private function settleWalletRefund(
        Reservation $reservation,
        Payment $payment,
        PaymentRefund $refund,
        int $amount,
        ?ReservationPassenger $passenger = null,
    ): void {
        if ($refund->destination === PaymentRefundDestination::WalletCash) {
            $routed = $this->routeRefundToWallet->handle($reservation, $payment, $amount, $refund->reference);

            if ($routed !== null) {
                $refund->update([
                    'status' => PaymentRefundStatus::Completed,
                    'completed_at' => now(),
                    'metadata' => array_merge((array) ($refund->getAttribute('metadata') ?? []), [
                        'wallet_uuid' => $routed['wallet']->uuid,
                        'wallet_points' => $routed['points'],
                        'wallet_cash' => $routed['cash'],
                    ]),
                ]);
            }
        }

        $this->applyLoyaltyCorrection->handle($reservation, $amount, $passenger, $refund);
    }

    /** Returns true only for an authorized KORA Point finance refund. */
    private function authorizeCancellation(Reservation $reservation, User $actor, bool $pointRefund = false): bool
    {
        $pointSale = KoraPointSale::query()->where('reservation_id', $reservation->getKey())->exists();
        if ($pointSale || $actor->isKoraPointUser()) {
            if ($pointSale && $pointRefund && ! $actor->isKoraPointUser() && $actor->can('kora-points.finance')) {
                return true;
            }
            throw new AuthorizationException;
        }
        Gate::forUser($actor)->authorize('cancel', [$reservation, $pointSale]);

        return false;
    }
}
