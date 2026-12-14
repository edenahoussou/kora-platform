<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\DynamicPricing\Actions\RecordPromotionRedemptionAction;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Fiscalization\Models\FiscalInvoice;
use App\Modules\Payments\Actions\CreateSalePaymentAction;
use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Ticketing\Data\TicketIssuanceStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Encaissement déclaré d'une vente convoyeur (MEZ-197) : espèces remises au
 * convoyeur ou Mobile Money déclaré (numéro + référence, SANS checkout PSP).
 *
 * Reprend la discipline de RecordCounterSalePaymentAction (transaction
 * atomique, verrou pessimiste, idempotence stricte, montant recalculé
 * serveur) mais SANS caisse : l'argent reste physiquement sur le convoyeur,
 * la traçabilité est portée par une créance `onboard_receivables`
 * (cash_due | momo_declared) que la direction suit jusqu'au reversement
 * ou au rapprochement.
 *
 * Le billet n'est émis qu'après succès de cette transaction (le contrôleur
 * dispatch ensuite IssueReservationTicketsJob, comme au guichet).
 */
class RecordOnboardSalePaymentAction
{
    public function __construct(
        private readonly CreateSalePaymentAction $createPayment,
        private readonly RecordPromotionRedemptionAction $recordPromotionRedemption,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{reservation: Reservation, payment: Payment, receivable: OnboardReceivable, replayed: bool}
     *
     * @throws ValidationException
     */
    public function execute(Departure $departure, Reservation $reservation, User $seller, array $attributes): array
    {
        return DB::transaction(function () use ($departure, $reservation, $seller, $attributes): array {
            $lockedReservation = Reservation::query()
                ->with(['segments', 'passengers'])
                ->whereKey($reservation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $idempotencyKey = (string) $attributes['idempotency_key'];
            $existingPayment = Payment::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existingPayment !== null) {
                if ($existingPayment->verified_by !== $seller->getKey() || ! $this->matchesReplay($existingPayment, $lockedReservation, $attributes)) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Cette clé de paiement a déjà été utilisée avec un contenu différent.',
                    ]);
                }

                return [
                    'reservation' => $lockedReservation,
                    'payment' => $existingPayment,
                    'receivable' => OnboardReceivable::query()
                        ->where('payment_id', $existingPayment->getKey())
                        ->firstOrFail(),
                    'replayed' => true,
                ];
            }

            $this->ensureReservationCanBePaid($lockedReservation, $seller);

            $method = PaymentMethod::from((string) $attributes['method']);
            $total = (int) $lockedReservation->total_amount;

            if ((int) ($attributes['amount'] ?? -1) !== $total) {
                throw ValidationException::withMessages([
                    'amount' => 'Le montant du paiement doit correspondre au total calculé par le serveur.',
                ]);
            }

            if (Payment::query()
                ->where('reservation_id', $lockedReservation->getKey())
                ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Confirmed->value])
                ->exists()) {
                throw ValidationException::withMessages([
                    'reservation' => 'Cette réservation possède déjà un paiement.',
                ]);
            }

            $payment = $this->createPayment->execute(
                $this->paymentData($method, $attributes, $lockedReservation, $seller, $total)
            );

            $lockedReservation->update([
                'selling_agency_id' => $seller->agency_id,
                'status' => ReservationStatus::Paid,
                'ticket_issuance_status' => TicketIssuanceStatus::Pending,
                'ticket_issuance_error' => null,
                'draft_data' => null,
            ]);
            $lockedReservation->segments()->update(['status' => ReservationSegmentStatus::Paid]);

            // La promotion gelée sur le devis se consomme au passage payé,
            // comme au guichet — jamais au devis ni au hold abandonné.
            $this->recordPromotionRedemption->execute($lockedReservation);

            // Même circuit fiscal que le guichet : facture interne créée en
            // pending, la transmission MECeF est reprise par le job existant
            // après émission des billets (aucun développement spécifique bord).
            FiscalInvoice::query()->firstOrCreate(
                ['reservation_id' => $lockedReservation->getKey()],
                [
                    'payment_id' => $payment->getKey(),
                    'kora_reference' => 'KORA-'.Str::upper(Str::substr(str_replace('-', '', $lockedReservation->uuid), 0, 16)),
                    'status' => FiscalInvoiceStatus::Pending,
                    'total_without_tax' => $total,
                    'total_tax' => 0,
                    'total_with_tax' => $total,
                    'tax_snapshot' => [
                        'taxRate' => 0,
                        'taxCode' => 'exempt',
                        'source' => 'onboard_sale',
                    ],
                ],
            );

            $isCash = $method === PaymentMethod::Cash;
            // Porteur de la créance : le convoyeur pour lui-même, l'agence
            // pour un agent ou un chef d'agence (l'espèces est en caisse).
            $holderType = OnboardHolderType::for($seller);
            $receivable = OnboardReceivable::query()->create([
                'payment_id' => $payment->getKey(),
                'holder_type' => $holderType,
                'conductor_user_id' => $seller->getKey(),
                'agency_id' => $seller->agency_id,
                'departure_id' => $departure->getKey(),
                'kind' => $isCash ? OnboardReceivableKind::CashDue : OnboardReceivableKind::MomoDeclared,
                'amount' => $total,
                'currency' => $lockedReservation->currency,
                'verification_status' => $isCash ? null : OnboardMomoVerificationStatus::Pending,
                'status' => OnboardReceivableStatus::Pending,
            ]);

            activity('onboard-sales')
                ->event('payment_recorded')
                ->performedOn($payment)
                ->causedBy($seller)
                ->withProperties([
                    'reservation_reference' => $lockedReservation->reference,
                    'departure_uuid' => $departure->uuid,
                    'agency_uuid' => $seller->agency?->uuid,
                    'holder_type' => $holderType->value,
                    'payment_uuid' => $payment->uuid,
                    'receivable_uuid' => $receivable->uuid,
                    'method' => $method->value,
                    'kind' => $receivable->kind->value,
                    'amount' => $total,
                    'currency' => $lockedReservation->currency,
                ])
                ->log('onboard_sale.payment.recorded');

            return [
                'reservation' => $lockedReservation,
                'payment' => $payment,
                'receivable' => $receivable,
                'replayed' => false,
            ];
        });
    }

    /**
     * Mêmes gardes que le guichet, adaptées au canal bord : réservation de
     * canal onboard, créée par le convoyeur appelant, encore vivante, avec
     * tous les voyageurs renseignés.
     *
     * @throws ValidationException
     */
    private function ensureReservationCanBePaid(Reservation $reservation, User $seller): void
    {
        if ($reservation->channel !== ReservationChannel::Onboard) {
            throw ValidationException::withMessages([
                'reservation' => 'Cette réservation ne peut pas être encaissée depuis ce parcours.',
            ]);
        }

        // Le vendeur encaisse la vente qu'il a lui-même ouverte. Un vendeur
        // d'agence peut en plus encaisser le hold ouvert par un collègue de
        // la même agence : au comptoir, le chef d'agence encaisse bien les
        // ventes de ses assistants, et la créance est portée par l'agence.
        $byColleagueInAgency = OnboardHolderType::for($seller)->isAgency()
            && $reservation->created_by_user_id !== $seller->getKey()
            && $reservation->creator()->where('agency_id', $seller->agency_id)->exists();

        if ($reservation->created_by_user_id !== $seller->getKey() && ! $byColleagueInAgency) {
            throw ValidationException::withMessages([
                'reservation' => 'Cette vente n’est pas attribuée à ce vendeur.',
            ]);
        }

        if (! in_array($reservation->status, [ReservationStatus::Held, ReservationStatus::Confirmed], true)) {
            throw ValidationException::withMessages([
                'reservation' => 'Cette réservation est déjà payée, ticketée ou clôturée.',
            ]);
        }

        if ($reservation->expires_at === null || $reservation->expires_at->isPast()) {
            $reservation->update([
                'status' => ReservationStatus::Expired,
                'draft_data' => null,
            ]);
            $reservation->segments()
                ->where('status', ReservationSegmentStatus::Held->value)
                ->update([
                    'status' => ReservationSegmentStatus::Expired,
                    'released_at' => now(),
                ]);

            throw ValidationException::withMessages([
                'reservation' => 'Le délai de réservation est expiré. Sélectionnez à nouveau les places.',
            ]);
        }

        $logicalPassengerCount = $reservation->segments->pluck('passenger_index')->filter(fn (mixed $index): bool => $index !== null)->unique()->count();
        $expectedPassengerCount = $logicalPassengerCount > 0 ? $logicalPassengerCount : $reservation->segments->count();
        if ($reservation->passengers->count() === 0 || $reservation->passengers->count() !== $expectedPassengerCount) {
            throw ValidationException::withMessages([
                'reservation' => 'Renseignez tous les passagers avant d’enregistrer l’encaissement.',
            ]);
        }
    }

    /**
     * Rejeu idempotent : la même clé doit rejouer exactement le même contenu,
     * sinon c'est une erreur client (422), jamais un second encaissement.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function matchesReplay(Payment $payment, Reservation $reservation, array $attributes): bool
    {
        if ($payment->payer_name !== (trim((string) ($attributes['payer_name'] ?? '')) ?: null)
            || $payment->payer_phone !== (trim((string) ($attributes['payer_phone'] ?? '')) ?: null)
            || $payment->reservation_id !== $reservation->getKey()
            || $payment->method?->value !== (string) ($attributes['method'] ?? '')
            || (int) $payment->amount !== (int) ($attributes['amount'] ?? -1)) {
            return false;
        }

        if ($payment->method === PaymentMethod::Cash) {
            return (int) $payment->cash_received_amount === (int) ($attributes['cash_received_amount'] ?? -1);
        }

        return $payment->mobile_money_network?->value === (string) ($attributes['mobile_money_network'] ?? '')
            && $payment->provider_reference === trim((string) ($attributes['provider_reference'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function paymentData(
        PaymentMethod $method,
        array $attributes,
        Reservation $reservation,
        User $seller,
        int $total,
    ): array {
        $base = [
            'reservation_id' => $reservation->getKey(),
            'method' => $method,
            'idempotency_key' => (string) $attributes['idempotency_key'],
            'amount' => $total,
            'currency' => $reservation->currency,
            'status' => PaymentStatus::Confirmed,
            'confirmed_at' => now(),
            'cash_session_id' => null, // pas de caisse à bord : l'argent suit le convoyeur
            'verified_by' => $seller->getKey(),
            'verified_at' => now(),
            'payer_phone' => trim((string) ($attributes['payer_phone'] ?? '')) ?: null,
            'payer_name' => trim((string) ($attributes['payer_name'] ?? '')) ?: null,
            'provider_payload' => ['manualVerification' => true, 'channel' => 'onboard'],
        ];

        if ($method === PaymentMethod::Cash) {
            $received = (int) ($attributes['cash_received_amount'] ?? -1);

            if ($received < $total) {
                throw ValidationException::withMessages([
                    'cash_received_amount' => 'Le montant reçu est insuffisant.',
                ]);
            }

            return $base + [
                'provider' => 'cash',
                'cash_received_amount' => $received,
                'change_amount' => $received - $total,
            ];
        }

        // Mobile Money DÉCLARÉ : le convoyeur atteste que le dépôt a été
        // fait (réseau + référence). Aucun PSP, aucun redirect ; le
        // rapprochement effectif est un acte distinct (verify-momo) porté
        // par la créance, pas par le paiement.
        return $base + [
            'provider' => (string) $attributes['mobile_money_network'],
            'mobile_money_network' => MobileMoneyNetwork::from((string) $attributes['mobile_money_network']),
            'provider_reference' => trim((string) $attributes['provider_reference']),
        ];
    }
}
