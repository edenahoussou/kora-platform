<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\Data\PaymentMethod;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Jeu de données de démonstration pour le suivi des ventes convoyeur
 * (créances espèces, reversements partiels, déclarations MoMo) visible
 * dans Caisse et dans la page Reversements convoyeurs.
 *
 * Usage : php artisan db:seed --class=KoraOnboardRecoveryDemoSeeder
 */
class KoraOnboardRecoveryDemoSeeder extends Seeder
{
    public function run(): void
    {
        $agency = Agency::query()->where('code', 'CTN')->first()
            ?? Agency::query()->orderBy('id')->first();
        if ($agency === null) {
            $this->command?->warn('Aucune agence en base : seeder ignoré.');

            return;
        }

        $conductors = User::query()->role('conductor')->where('agency_id', $agency->getKey())->limit(2)->get();
        if ($conductors->isEmpty()) {
            $conductors = User::query()->where('agency_id', $agency->getKey())->limit(2)->get();
        }
        $manager = User::query()->role('agency_manager')->where('agency_id', $agency->getKey())->first()
            ?? User::query()->where('agency_id', $agency->getKey())->first();

        if ($conductors->isEmpty() || $manager === null) {
            $this->command?->warn('Pas assez d\'utilisateurs dans l\'agence : seeder ignoré.');

            return;
        }

        $conductorA = $conductors->get(0);
        $conductorB = $conductors->get(1) ?? $conductors->get(0);
        $departureA = $this->departureFor($conductorA);
        $departureB = $this->departureFor($conductorB);

        // --- Convoyeur A : ventes espèces + reversements partiels/en attente ---
        $a1 = $this->sale($conductorA, $agency, $departureA, PaymentMethod::Cash, 12000, daysAgo: 3);
        $a2 = $this->sale($conductorA, $agency, $departureA, PaymentMethod::Cash, 8000, daysAgo: 2);
        $a3 = $this->sale($conductorA, $agency, $departureA, PaymentMethod::Cash, 5000, daysAgo: 1);

        // Reversement confirmé : 10 000 sur la plus ancienne créance.
        $this->remit($conductorA, $manager, $agency, [[$a1, 10000]], OnboardRemittanceStatus::Confirmed, daysAgo: 1, conductorOk: true, receiverOk: true, reference: 'REM-CTA-001');
        // Reversement déclaré : 5 000 en attente de réception agence.
        $this->remit($conductorA, $manager, $agency, [[$a1, 2000], [$a2, 3000]], OnboardRemittanceStatus::Declared, daysAgo: 0, conductorOk: true, receiverOk: false, reference: 'REM-CTA-002');

        // --- Convoyeur A : Mobile Money ---
        $this->sale($conductorA, $agency, $departureA, PaymentMethod::MobileMoney, 12000, MobileMoneyNetwork::MtnMomo, 'MM-DEMO-1001', daysAgo: 2, verification: OnboardMomoVerificationStatus::Pending);
        $this->sale($conductorA, $agency, $departureA, PaymentMethod::MobileMoney, 7500, MobileMoneyNetwork::MoovFlooz, 'MF-DEMO-2002', daysAgo: 1, verification: OnboardMomoVerificationStatus::Pending);
        $this->sale($conductorA, $agency, $departureA, PaymentMethod::MobileMoney, 6000, MobileMoneyNetwork::CeltiisCash, 'CC-DEMO-3003', daysAgo: 2, verification: OnboardMomoVerificationStatus::Verified, verifier: $manager);
        $this->sale($conductorA, $agency, $departureA, PaymentMethod::MobileMoney, 5000, MobileMoneyNetwork::MtnMomo, 'MM-DEMO-4004', daysAgo: 1, verification: OnboardMomoVerificationStatus::Rejected, verifier: $manager, note: 'Référence introuvable sur le relevé MTN');

        // --- Convoyeur B : une vente espèces non reversée + un rejet ---
        $this->sale($conductorB, $agency, $departureB, PaymentMethod::Cash, 7000, daysAgo: 1);
        $b2 = $this->sale($conductorB, $agency, $departureB, PaymentMethod::Cash, 3000, daysAgo: 1);
        $this->remit($conductorB, $manager, $agency, [[$b2, 3000]], OnboardRemittanceStatus::Rejected, daysAgo: 0, conductorOk: true, receiverOk: false, reference: 'REM-CTB-001', rejectReason: 'Écart de caisse constaté au comptage');
        $this->sale($conductorB, $agency, $departureB, PaymentMethod::MobileMoney, 4000, MobileMoneyNetwork::MtnMomo, 'MM-DEMO-5005', daysAgo: 0, verification: OnboardMomoVerificationStatus::Pending);

        $this->refreshReceivableStatuses($agency);

        $this->command?->info('Données de démonstration convoyeur créées pour '.$agency->name.'.');
    }

    private function departureFor(User $conductor): Departure
    {
        $line = Line::query()->firstOrCreate(
            ['code' => 'DEMO-ONB'],
            [
                'name' => 'Cotonou - Parakou (démo)',
                'type' => 'nationale',
                'countries_crossed' => ['BJ'],
                'distance_km' => 420,
                'estimated_duration_minutes' => 360,
                'status' => 'active',
            ],
        );

        $bus = Bus::query()->firstOrCreate(
            ['registration_number' => 'DEMO-ONB-BUS'],
            ['brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 4, 'status' => 'active'],
        );

        return Departure::query()->create([
            'line_id' => $line->getKey(),
            'bus_id' => $bus->getKey(),
            'departure_date' => now()->toDateString(),
            'departure_time' => '06:30',
            'status' => 'departed',
            'conductor_id' => $conductor->getKey(),
            'departed_at' => now()->subHours(5),
        ]);
    }

    private function sale(
        User $conductor,
        Agency $agency,
        Departure $departure,
        PaymentMethod $method,
        int $amount,
        ?MobileMoneyNetwork $network = null,
        ?string $reference = null,
        int $daysAgo = 0,
        ?OnboardMomoVerificationStatus $verification = null,
        ?User $verifier = null,
        ?string $note = null,
    ): OnboardReceivable {
        $at = now()->subDays($daysAgo)->setTime(9, 0);
        $isCash = $method === PaymentMethod::Cash;

        $payment = Payment::query()->create([
            'provider' => $isCash ? 'cash' : (string) $network?->value,
            'method' => $method,
            'mobile_money_network' => $network,
            'provider_reference' => $reference,
            'idempotency_key' => 'demo-onb-'.Str::uuid(),
            'amount' => $amount,
            'currency' => 'XOF',
            'status' => PaymentStatus::Confirmed,
            'confirmed_at' => $at,
            'verified_by' => $conductor->getKey(),
            'verified_at' => $at,
            'payer_name' => fake()->name(),
            'payer_phone' => '+229'.fake()->numerify('########'),
            'cash_received_amount' => $isCash ? $amount : null,
            'sale_support' => 'p501',
            'seller_snapshot' => [
                'uuid' => $conductor->uuid,
                'name' => $conductor->name,
                'role' => 'conductor',
                'agency_uuid' => $agency->uuid,
                'agency_name' => $agency->name,
                'terminal' => 'DEMO-P501',
            ],
            'provider_payload' => ['manualVerification' => true, 'channel' => 'onboard', 'demo' => true],
        ]);
        $payment->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        $receivable = OnboardReceivable::query()->create([
            'payment_id' => $payment->getKey(),
            'holder_type' => OnboardHolderType::User,
            'conductor_user_id' => $conductor->getKey(),
            'agency_id' => $agency->getKey(),
            'departure_id' => $departure->getKey(),
            'kind' => $isCash ? OnboardReceivableKind::CashDue : OnboardReceivableKind::MomoDeclared,
            'amount' => $amount,
            'currency' => 'XOF',
            'verification_status' => $isCash ? null : ($verification ?? OnboardMomoVerificationStatus::Pending),
            'verified_by' => $verifier?->getKey(),
            'verified_at' => $verifier !== null ? $at->copy()->addHours(3) : null,
            'verification_note' => $note,
            'status' => OnboardReceivableStatus::Pending,
        ]);
        $receivable->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $receivable;
    }

    /**
     * @param  list<array{0: OnboardReceivable, 1: int}>  $allocations
     */
    private function remit(
        User $conductor,
        User $manager,
        Agency $agency,
        array $allocations,
        OnboardRemittanceStatus $status,
        int $daysAgo,
        bool $conductorOk,
        bool $receiverOk,
        ?string $reference = null,
        ?string $rejectReason = null,
    ): OnboardRemittance {
        $at = now()->subDays($daysAgo)->setTime(17, 30);
        $amount = array_sum(array_map(fn (array $pair): int => $pair[1], $allocations));

        $remittance = OnboardRemittance::query()->create([
            'holder_type' => OnboardHolderType::User,
            'conductor_user_id' => $conductor->getKey(),
            'agency_id' => $agency->getKey(),
            'received_by' => $manager->getKey(),
            'amount' => $amount,
            'currency' => 'XOF',
            'reference' => $reference,
            'status' => $status,
            'declared_at' => $at,
            'declared_by' => $manager->getKey(),
            'conductor_confirmed_at' => $conductorOk ? $at->copy()->addHour() : null,
            'conductor_confirmed_by' => $conductorOk ? $conductor->getKey() : null,
            'receiver_confirmed_at' => $receiverOk ? $at->copy()->addHours(2) : null,
            'receiver_confirmed_by' => $receiverOk ? $manager->getKey() : null,
            'rejection_reason' => $rejectReason,
        ]);
        $remittance->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        foreach ($allocations as [$receivable, $allocationAmount]) {
            $remittance->allocations()->create([
                'receivable_id' => $receivable->getKey(),
                'amount' => $allocationAmount,
            ]);
        }

        return $remittance;
    }

    private function refreshReceivableStatuses(Agency $agency): void
    {
        OnboardReceivable::query()
            ->where('agency_id', $agency->getKey())
            ->where('kind', OnboardReceivableKind::CashDue)
            ->with(['allocations.remittance'])
            ->get()
            ->each(function (OnboardReceivable $receivable): void {
                $remitted = $receivable->allocations
                    ->filter(fn ($allocation) => $allocation->remittance?->status === OnboardRemittanceStatus::Confirmed)
                    ->sum('amount');
                $receivable->status = $remitted >= (int) $receivable->amount
                    ? OnboardReceivableStatus::Settled
                    : ($remitted > 0 ? OnboardReceivableStatus::PartiallyRemitted : OnboardReceivableStatus::Pending);
                $receivable->save();
            });
    }
}
