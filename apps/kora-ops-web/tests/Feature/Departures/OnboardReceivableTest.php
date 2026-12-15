<?php

use App\Models\User;
use App\Modules\Cash\Services\CashSupervision;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Notifications\Data\OpsNotificationType;
use App\Modules\Notifications\Mail\OpsAlertMail;
use App\Modules\Notifications\Models\OpsNotification;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    app(OperationsSettings::class)->onboardSalesEnabled = true;
});

/**
 * Deux ventes espèces du même convoyeur (2 × 4500) puis appel au endpoint
 * de reversement par le manager donné.
 */
function onboardTwoCashSales(): array
{
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $world = onboardSaleWorld($conductor);
    $departure = $world['departure'];

    $first = onboardHeldReservation($departure, $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $conductor, $first)->assertCreated();

    $second = onboardHeldReservation($departure, $conductor, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $conductor, $second)->assertCreated();

    return [$agency, $conductor, $departure];
}

/** @return array<string, string> */
function opsHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('ops:web', ['*'], now()->addDay())->plainTextToken];
}

it('lists receivables scoped to the manager agency, network-wide for the director', function (): void {
    [$agency, $conductor] = onboardTwoCashSales();

    $otherAgency = Agency::factory()->create();
    $otherConductor = onboardSaleUser('conductor', $otherAgency->id);
    $otherWorld = onboardSaleWorld($otherConductor);
    $otherReservation = onboardHeldReservation($otherWorld['departure'], $otherConductor, $otherWorld['seats'][0], $otherWorld['stops'][0], $otherWorld['stops'][2]);
    onboardPay($otherWorld['departure'], $otherConductor, $otherReservation)->assertCreated();

    // Le manager d'agence ne voit que SON agence.
    $manager = onboardSaleUser('agency_manager', $agency->id);
    $response = $this->withHeaders(opsHeaders($manager))
        ->getJson('/api/v1/ops/onboard-receivables')
        ->assertOk();

    expect($response->json('meta.total'))->toBe(2);
    expect(collect($response->json('data'))->pluck('seller.uuid')->unique()->all())->toBe([$conductor->uuid]);

    // Le directeur des opérations voit tout le réseau.
    $director = onboardSaleUser('operations_director');
    $network = $this->withHeaders(opsHeaders($director))
        ->getJson('/api/v1/ops/onboard-receivables')
        ->assertOk();

    expect($network->json('meta.total'))->toBe(3);
});

it('forbids the receivables endpoints to a role without permission', function (): void {
    [$agency] = onboardTwoCashSales();

    $agent = onboardSaleUser('agency_agent', $agency->id);
    $this->withHeaders(opsHeaders($agent))
        ->getJson('/api/v1/ops/onboard-receivables')
        ->assertForbidden();

    $this->withHeaders(opsHeaders($agent))
        ->postJson('/api/v1/ops/onboard-receivables/remit', [
            'conductor_uuid' => (string) User::query()->firstWhere('agency_id', $agency->id)->uuid,
            'amount' => 1000,
        ])
        ->assertForbidden();
});

it('records partial remittances with FIFO allocation until fully settled', function (): void {
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);

    // Premier reversement : 5000 sur 9000 dus (2 ventes de 4500).
    $first = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 5000,
        'reference' => 'REM-01',
    ])->assertCreated();

    // La remise naît déclarée : elle alloue en FIFO mais n'éteint rien.
    $remittance = OnboardRemittance::query()->where('uuid', $first->json('data.remittance_uuid'))->firstOrFail();
    expect($remittance->status->value)->toBe('declared');

    $receivables = OnboardReceivable::query()->orderBy('created_at')->orderBy('id')->get();
    expect($receivables[0]->outstandingAmount())->toBe(4500)
        ->and($receivables[0]->declaredPendingAmount())->toBe(4500)
        ->and($receivables[0]->availableAmount())->toBe(0)
        ->and($receivables[1]->declaredPendingAmount())->toBe(500)
        ->and($receivables[1]->availableAmount())->toBe(4000);

    onboardCashSession($manager);
    $this->withHeaders(opsHeaders($conductor))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm"
    )->assertOk()->assertJsonPath('data.settled', false);

    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm"
    )->assertOk()->assertJsonPath('data.settled', true);

    $receivables = OnboardReceivable::query()->orderBy('created_at')->orderBy('id')->get();
    expect($receivables[0]->status)->toBe(OnboardReceivableStatus::Settled)
        ->and($receivables[0]->outstandingAmount())->toBe(0)
        ->and($receivables[1]->status)->toBe(OnboardReceivableStatus::PartiallyRemitted)
        ->and($receivables[1]->outstandingAmount())->toBe(4000);

    // Deuxième reversement, déclaré puis confirmé : solde complet.
    $second = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 4000,
    ])->assertCreated();

    $secondRemittance = OnboardRemittance::query()->where('uuid', $second->json('data.remittance_uuid'))->firstOrFail();
    $this->withHeaders(opsHeaders($conductor))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$secondRemittance->uuid}/confirm"
    )->assertOk();
    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$secondRemittance->uuid}/confirm"
    )->assertOk();

    $receivables = OnboardReceivable::query()->orderBy('created_at')->orderBy('id')->get();
    expect($receivables[1]->status)->toBe(OnboardReceivableStatus::Settled)
        ->and($receivables[1]->outstandingAmount())->toBe(0);

    // Historique complet : 2 remises, 3 allocations, somme exacte.
    expect(OnboardRemittance::query()->count())->toBe(2);
    expect((int) OnboardRemittance::query()->sum('amount'))->toBe(9000);
});

it('rejects a remittance above the outstanding balance, a negative amount, or without any due', function (): void {
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);

    // Au-delà du dû (9000) : refusé, rien d'écrit.
    $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 9001,
    ])->assertUnprocessable();
    expect(OnboardRemittance::query()->count())->toBe(0);

    // Montant négatif : validation.
    $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => -50,
    ])->assertUnprocessable();

    // Convoyeur sans créance : refusé proprement.
    $poorConductor = onboardSaleUser('conductor', $agency->id);
    $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $poorConductor->uuid,
        'amount' => 100,
    ])->assertUnprocessable();
});

it('verifies a declared mobile money receivable and settles it', function (): void {
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $world = onboardSaleWorld($conductor);

    $reservationUuid = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $reservationUuid, [
        'method' => 'mobile_money',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-884512',
        'payer_phone' => '+22997000100',
        'cash_received_amount' => null,
    ])->assertCreated();

    $receivable = OnboardReceivable::query()->sole();
    $daf = onboardSaleUser('daf');

    $response = $this->withHeaders(opsHeaders($daf))->postJson(
        "/api/v1/ops/onboard-receivables/{$receivable->uuid}/verify-momo",
        ['decision' => 'verified', 'note' => 'Vu sur le compte MTN agence.'],
    )->assertOk();

    expect($response->json('data.verification_status'))->toBe('verified')
        ->and($response->json('data.status'))->toBe('settled');

    $receivable->refresh();
    expect($receivable->verification_status)->toBe(OnboardMomoVerificationStatus::Verified)
        ->and($receivable->status)->toBe(OnboardReceivableStatus::Settled)
        ->and($receivable->verified_by)->toBe($daf->id);

    // Double vérification : refusée.
    $this->withHeaders(opsHeaders($daf))->postJson(
        "/api/v1/ops/onboard-receivables/{$receivable->uuid}/verify-momo",
        ['decision' => 'verified'],
    )->assertUnprocessable();
});

it('keeps a rejected momo declaration open and rejects verification on cash dues', function (): void {
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $world = onboardSaleWorld($conductor);

    $momoReservation = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $momoReservation, [
        'method' => 'mobile_money',
        'mobile_money_network' => 'moov_flooz',
        'provider_reference' => 'MV-9',
        'payer_phone' => '+22997000300',
        'cash_received_amount' => null,
    ])->assertCreated();

    $cashReservation = onboardHeldReservation($world['departure'], $conductor, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $cashReservation)->assertCreated();

    $daf = onboardSaleUser('daf');
    $momo = OnboardReceivable::query()->where('kind', OnboardReceivableKind::MomoDeclared->value)->sole();
    $cash = OnboardReceivable::query()->where('kind', OnboardReceivableKind::CashDue->value)->sole();

    // Rejet MoMo : la créance reste ouverte, marquée rejected (anomalie).
    $this->withHeaders(opsHeaders($daf))->postJson(
        "/api/v1/ops/onboard-receivables/{$momo->uuid}/verify-momo",
        ['decision' => 'rejected', 'note' => 'Référence introuvable sur le compte.'],
    )->assertOk();

    $momo->refresh();
    expect($momo->verification_status)->toBe(OnboardMomoVerificationStatus::Rejected)
        ->and($momo->status)->toBe(OnboardReceivableStatus::Pending);

    // Pas de rapprochement MoMo sur une créance espèces.
    $this->withHeaders(opsHeaders($daf))->postJson(
        "/api/v1/ops/onboard-receivables/{$cash->uuid}/verify-momo",
        ['decision' => 'verified'],
    )->assertUnprocessable();
});

it('reflects the remittance in the conductor sales recap', function (): void {
    [$agency, $conductor, $departure] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);

    $remit = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 5000,
    ])->assertCreated();

    $uuid = $remit->json('data.remittance_uuid');
    onboardCashSession($manager);
    $this->withHeaders(opsHeaders($conductor))->postJson("/api/v1/ops/onboard-receivables/remittances/{$uuid}/confirm")->assertOk();
    $this->withHeaders(opsHeaders($manager))->postJson("/api/v1/ops/onboard-receivables/remittances/{$uuid}/confirm")->assertOk();

    $response = $this->withHeaders(onboardSaleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sales")
        ->assertOk();

    expect($response->json('data.cash_total'))->toBe(9000)
        ->and($response->json('data.cash_remitted'))->toBe(5000)
        ->and($response->json('data.cash_outstanding'))->toBe(4000);
});

it('refuses holds without a financial session for both agency roles', function (string $role): void {
    app(OperationsSettings::class)->terminalCounterEnabled = true;
    $agent = onboardSaleUser($role);
    $world = onboardSaleWorld($agent, 'scheduled');
    $departure = $world['departure'];
    $departure->update(['departure_date' => now()->addDay()->toDateString()]);
    $url = "/api/v1/ops/departures/{$departure->uuid}/sale";
    $quote = $this->withHeaders(onboardSaleHeaders($agent))->postJson("$url/quote", ['origin_stop_uuid' => $world['stops'][0]->uuid, 'destination_stop_uuid' => $world['stops'][2]->uuid, 'passenger_count' => 1])->assertCreated();
    $this->withHeaders(onboardSaleHeaders($agent))->postJson("$url/hold", ['itinerary_quote_uuid' => $quote->json('data.itinerary_quote_uuid'), 'idempotency_key' => 'counter-no-session', 'payer' => ['type' => 'personal', 'phone' => '+22997000999', 'name' => 'Awa Bio'], 'passengers' => [['passenger_index' => 0, 'leg_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid]]])->assertUnprocessable()->assertJsonValidationErrors('cash_session');
})->with(['agency_agent', 'agency_manager']);

it('refuses a remittance that targets both a conductor and an agency', function (): void {
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);

    $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'agency_uuid' => $agency->uuid,
        'amount' => 1000,
    ])->assertStatus(422)->assertJsonValidationErrors(['agency_uuid']);
});

it('isolates the agency remittance from another agency', function (): void {
    onboardTwoCashSales();
    $otherAgency = Agency::factory()->create();
    $otherManager = onboardSaleUser('agency_manager', $otherAgency->id);

    $this->withHeaders(opsHeaders($otherManager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'agency_uuid' => $otherAgency->uuid,
        'amount' => 1000,
    ])->assertStatus(422)->assertJsonValidationErrors(['agency_uuid']);

    // Une agence ne peut pas reverser pour une autre agence que la sienne.
    $thirdAgency = Agency::factory()->create();
    $this->withHeaders(opsHeaders($otherManager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'agency_uuid' => $thirdAgency->uuid,
        'amount' => 1000,
    ])->assertUnprocessable();
});

it('notifies only the conductor when a remittance is declared', function (): void {
    Mail::fake();
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);
    $otherConductor = onboardSaleUser('conductor', $agency->id);
    $admin = onboardSaleUser('system_admin');
    $director = onboardSaleUser('operations_director', $agency->id);

    $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 1000,
    ])->assertCreated();

    $event = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::OnboardRemittanceDeclared->value)
        ->sole();
    $recipientIds = OpsNotification::query()->where('event_id', $event->id)->pluck('user_id')->all();

    expect($recipientIds)->toBe([$conductor->id]);
    Mail::assertSent(OpsAlertMail::class, fn ($mail) => $mail->hasTo($conductor->email) && $mail->cc === []);
});

it('notifies only the agency chiefs when the conductor confirms a remittance', function (): void {
    Mail::fake();
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);
    $otherAgencyManager = onboardSaleUser('agency_manager', Agency::factory()->create()->id);
    $admin = onboardSaleUser('system_admin');

    $remit = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 1000,
    ])->assertCreated();

    $uuid = $remit->json('data.remittance_uuid');
    Mail::fake(); // reset to isolate confirmation notification

    $this->withHeaders(opsHeaders($conductor))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$uuid}/confirm"
    )->assertOk()->assertJsonPath('data.settled', false);

    $event = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::OnboardRemittanceConductorConfirmed->value)
        ->sole();
    $recipientIds = OpsNotification::query()->where('event_id', $event->id)->pluck('user_id')->sort()->values()->all();

    expect($recipientIds)->toContain($manager->id)
        ->and($recipientIds)->not->toContain($conductor->id)
        ->and($recipientIds)->not->toContain($otherAgencyManager->id)
        ->and($recipientIds)->not->toContain($admin->id);

    Mail::assertSent(OpsAlertMail::class, fn ($mail) => $mail->hasTo($manager->email) && $mail->cc === []);
    Mail::assertNotSent(OpsAlertMail::class, fn ($mail) => $mail->hasTo($admin->email) || $mail->hasTo($otherAgencyManager->email));
});

it('notifies only the counterparty on rejection and never the actor', function (): void {
    Mail::fake();
    [$agency, $conductor] = onboardTwoCashSales();
    $manager = onboardSaleUser('agency_manager', $agency->id);

    $remit = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 1000,
    ])->assertCreated();
    $uuid = $remit->json('data.remittance_uuid');
    Mail::fake();

    // Manager rejects -> conductor is notified, manager is not
    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$uuid}/reject",
        ['reason' => 'Montant erroné.']
    )->assertOk();

    $event = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::OnboardRemittanceRejected->value)
        ->sole();
    $recipientIds = OpsNotification::query()->where('event_id', $event->id)->pluck('user_id')->all();
    expect($recipientIds)->toBe([$conductor->id]);
});

it('notifies agency chiefs on momo pending and notifies conductor on momo rejection but never the actor', function (): void {
    Mail::fake();
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $manager = onboardSaleUser('agency_manager', $agency->id);
    $world = onboardSaleWorld($conductor);

    $reservationUuid = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $reservationUuid, [
        'method' => 'mobile_money',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MM-NOTIF-1',
        'payer_phone' => '+22997000100',
        'cash_received_amount' => null,
    ])->assertCreated();

    $pendingEvent = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::OnboardMomoPending->value)
        ->sole();
    $pendingRecipients = OpsNotification::query()->where('event_id', $pendingEvent->id)->pluck('user_id')->all();
    expect($pendingRecipients)->toContain($manager->id)
        ->and($pendingRecipients)->not->toContain($conductor->id);

    $receivable = OnboardReceivable::query()->sole();
    Mail::fake();
    $daf = onboardSaleUser('daf');
    $this->withHeaders(opsHeaders($daf))->postJson(
        "/api/v1/ops/onboard-receivables/{$receivable->uuid}/verify-momo",
        ['decision' => 'rejected', 'note' => 'Référence introuvable.'],
    )->assertOk();

    $rejectEvent = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::OnboardMomoRejected->value)
        ->sole();
    $rejectRecipients = OpsNotification::query()->where('event_id', $rejectEvent->id)->pluck('user_id')->all();
    expect($rejectRecipients)->toBe([$conductor->id]);
});

it('computes pendingActionsCount without the 30-row cap, scoped by agency and null without permission', function (): void {
    $agencyA = Agency::factory()->create();
    $agencyB = Agency::factory()->create();
    $managerA = onboardSaleUser('agency_manager', $agencyA->id);
    $managerB = onboardSaleUser('agency_manager', $agencyB->id);
    $agent = onboardSaleUser('agency_agent', $agencyA->id);

    $conductorA = onboardSaleUser('conductor', $agencyA->id);
    $conductorB = onboardSaleUser('conductor', $agencyB->id);

    for ($i = 0; $i < 31; $i++) {
        OnboardRemittance::query()->create([
            'holder_type' => OnboardHolderType::User,
            'conductor_user_id' => $conductorA->id,
            'agency_id' => $agencyA->id,
            'received_by' => $managerA->id,
            'amount' => 1000,
            'currency' => 'XOF',
            'status' => OnboardRemittanceStatus::Declared,
            'declared_at' => now(),
            'declared_by' => $managerA->id,
        ]);
    }

    OnboardRemittance::query()->create([
        'holder_type' => OnboardHolderType::User,
        'conductor_user_id' => $conductorB->id,
        'agency_id' => $agencyB->id,
        'received_by' => $managerB->id,
        'amount' => 1000,
        'currency' => 'XOF',
        'status' => OnboardRemittanceStatus::Declared,
        'declared_at' => now(),
        'declared_by' => $managerB->id,
    ]);

    foreach ([[$agencyA, $conductorA], [$agencyB, $conductorB]] as [$agency, $conductor]) {
        $world = onboardSaleWorld($conductor);
        $reservationUuid = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
        onboardPay($world['departure'], $conductor, $reservationUuid, [
            'method' => 'mobile_money',
            'mobile_money_network' => 'mtn_momo',
            'provider_reference' => 'MM-PEND-'.$agency->id,
            'payer_phone' => '+22997000100',
            'cash_received_amount' => null,
        ])->assertCreated();
    }

    $cashConductorA2 = onboardSaleUser('conductor', $agencyA->id);
    foreach ([$conductorA, $cashConductorA2] as $cashConductor) {
        $world = onboardSaleWorld($cashConductor);
        $reservationUuid = onboardHeldReservation($world['departure'], $cashConductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
        onboardPay($world['departure'], $cashConductor, $reservationUuid)->assertCreated();
    }
    $worldB = onboardSaleWorld($conductorB);
    $reservationUuidB = onboardHeldReservation($worldB['departure'], $conductorB, $worldB['seats'][0], $worldB['stops'][0], $worldB['stops'][2]);
    onboardPay($worldB['departure'], $conductorB, $reservationUuidB)->assertCreated();

    $service = app(CashSupervision::class);

    expect($service->pendingActionsCount($managerA))->toBe(31 + 1 + 2)
        ->and($service->pendingActionsCount($managerB))->toBe(1 + 1 + 1)
        ->and($service->pendingActionsCount($agent))->toBeNull();
});
