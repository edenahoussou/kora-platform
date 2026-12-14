<?php

use App\Models\User;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;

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

    // Double confirmation : agence puis convoyeur.
    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm"
    )->assertOk()->assertJsonPath('data.settled', false);

    $this->withHeaders(opsHeaders($conductor))->postJson(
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
    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$secondRemittance->uuid}/confirm"
    )->assertOk();
    $this->withHeaders(opsHeaders($conductor))->postJson(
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
    $this->withHeaders(opsHeaders($manager))->postJson("/api/v1/ops/onboard-receivables/remittances/{$uuid}/confirm")->assertOk();
    $this->withHeaders(opsHeaders($conductor))->postJson("/api/v1/ops/onboard-receivables/remittances/{$uuid}/confirm")->assertOk();

    $response = $this->withHeaders(onboardSaleHeaders($conductor))
        ->getJson("/api/v1/ops/departures/{$departure->uuid}/sales")
        ->assertOk();

    expect($response->json('data.cash_total'))->toBe(9000)
        ->and($response->json('data.cash_remitted'))->toBe(5000)
        ->and($response->json('data.cash_outstanding'))->toBe(4000);
});

it('holds the receivable of an agency sale on the agency, not on the seller', function (): void {
    // Retour lead : un agent d'agence vend depuis le mobile OPS, mais
    // l'espèces entre dans la caisse de l'agence. La créance est donc
    // opposée à l'agence ; le vendeur reste tracé.
    $agency = Agency::factory()->create();
    $agent = onboardSaleUser('agency_agent', $agency->id);
    $world = onboardSaleWorld($agent);
    $departure = $world['departure'];

    $reservation = onboardHeldReservation($departure, $agent, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $agent, $reservation)->assertCreated();

    $receivable = OnboardReceivable::query()->sole();
    expect($receivable->holder_type->value)->toBe('agency')
        ->and($receivable->agency_id)->toBe($agency->id)
        ->and($receivable->conductor_user_id)->toBe($agent->id);

    // Le convoyeur garde, lui, une créance personnelle.
    [$conductorAgency] = onboardTwoCashSales();
    $conductorHolders = OnboardReceivable::query()
        ->where('agency_id', $conductorAgency->id)
        ->pluck('holder_type')
        ->unique()
        ->all();

    expect($conductorHolders)->toHaveCount(1)
        ->and($conductorHolders[0]->value)->toBe('user');
});

it('lists an agency sale with its holder and its seller', function (): void {
    $agency = Agency::factory()->create();
    $agent = onboardSaleUser('agency_agent', $agency->id);
    $world = onboardSaleWorld($agent);
    $reservation = onboardHeldReservation($world['departure'], $agent, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $agent, $reservation)->assertCreated();

    $manager = onboardSaleUser('agency_manager', $agency->id);
    $response = $this->withHeaders(opsHeaders($manager))
        ->getJson('/api/v1/ops/onboard-receivables?holder_type=agency')
        ->assertOk();

    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.holder_type'))->toBe('agency')
        ->and($response->json('data.0.holder.agency_uuid'))->toBe($agency->uuid)
        ->and($response->json('data.0.holder.agency_code'))->toBe($agency->code)
        ->and($response->json('data.0.seller.uuid'))->toBe($agent->uuid);
});

it('remits the agency cash desk across all its terrain sellers', function (): void {
    $agency = Agency::factory()->create();
    $agent = onboardSaleUser('agency_agent', $agency->id);
    $manager = onboardSaleUser('agency_manager', $agency->id);

    $firstWorld = onboardSaleWorld($agent);
    $firstReservation = onboardHeldReservation($firstWorld['departure'], $agent, $firstWorld['seats'][0], $firstWorld['stops'][0], $firstWorld['stops'][2]);
    onboardPay($firstWorld['departure'], $agent, $firstReservation)->assertCreated();

    $secondReservation = onboardHeldReservation($firstWorld['departure'], $agent, $firstWorld['seats'][1], $firstWorld['stops'][0], $firstWorld['stops'][2]);
    onboardPay($firstWorld['departure'], $agent, $secondReservation)->assertCreated();

    // 2 × 4500 : une remise d'agence de 6000 solde la première créance et
    // entame la seconde, sans toucher aux créances personnelles.
    $response = $this->withHeaders(opsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'agency_uuid' => $agency->uuid,
        'amount' => 6000,
        'reference' => 'REM-AG-01',
    ])->assertCreated();

    expect($response->json('data.amount'))->toBe(6000)
        ->and($response->json('data.allocations'))->toHaveCount(2);

    $remittance = OnboardRemittance::query()->sole();
    expect($remittance->holder_type->value)->toBe('agency')
        ->and($remittance->agency_id)->toBe($agency->id)
        ->and($remittance->conductor_user_id)->toBe($manager->id);

    // Caisse d'agence : pas de convoyeur en face, la confirmation de
    // réception de l'agence suffit à solder.
    $this->withHeaders(opsHeaders($manager))->postJson(
        "/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm"
    )->assertOk()->assertJsonPath('data.settled', true);

    expect(OnboardReceivable::query()->orderBy('id')->get()->map(fn (OnboardReceivable $r): int => $r->outstandingAmount())->all())
        ->toBe([0, 3000]);
});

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
    ])->assertForbidden();
});
