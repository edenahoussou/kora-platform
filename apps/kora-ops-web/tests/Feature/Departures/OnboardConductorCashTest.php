<?php

use App\Models\User;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    config(['kora.departures.onboard_sales_enabled' => true]);
});

/** @return array<string, string> */
function cashOpsHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('ops:web', ['*'], now()->addDay())->plainTextToken];
}

/**
 * Deux ventes espèces (2 × 4500) du même convoyeur, puis déclaration d'une
 * remise de 4000 par le chef d'agence.
 *
 * @return array{agency: Agency, conductor: User, manager: User, remittance: OnboardRemittance}
 */
function onboardDeclaredRemittance(): array
{
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $world = onboardSaleWorld($conductor);

    $first = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $first)->assertCreated();

    $second = onboardHeldReservation($world['departure'], $conductor, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $second)->assertCreated();

    $manager = onboardSaleUser('agency_manager', $agency->id);
    $response = test()->withHeaders(cashOpsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 4000,
        'reference' => 'REM-CASH-01',
    ])->assertCreated();

    $remittance = OnboardRemittance::query()->where('uuid', $response->json('data.remittance_uuid'))->firstOrFail();

    return ['agency' => $agency, 'conductor' => $conductor, 'manager' => $manager, 'remittance' => $remittance];
}

/**
 * Somme des soldes ouverts, calculée en PHP (les accesseurs dérivent du
 * journal, ils ne sont pas des colonnes SQL).
 */
function onboardTotalOutstanding(): int
{
    return OnboardReceivable::query()->get()->sum(fn (OnboardReceivable $r): int => $r->outstandingAmount());
}

it('shows the conductor his own cash position: collected, due, pending confirmations', function (): void {
    ['conductor' => $conductor] = onboardDeclaredRemittance();

    $response = $this->withHeaders(onboardSaleHeaders($conductor))
        ->getJson('/api/v1/ops/conductor-cash')
        ->assertOk();

    expect($response->json('data.sales.count'))->toBe(2)
        ->and($response->json('data.sales.cash_count'))->toBe(2)
        ->and($response->json('data.sales.cash_collected'))->toBe(9000)
        ->and($response->json('data.cash.collected'))->toBe(9000)
        ->and($response->json('data.cash.remitted_confirmed'))->toBe(0)
        ->and($response->json('data.cash.declared_pending'))->toBe(4000)
        // L'argent déclaré n'est pas encore confirmé : la dette reste pleine.
        ->and($response->json('data.cash.due_to_agency'))->toBe(9000)
        ->and($response->json('data.cash.available_to_declare'))->toBe(5000)
        ->and($response->json('data.remittances.0.status'))->toBe('declared')
        ->and($response->json('data.remittances.0.awaiting'))->toBe(['conductor', 'receiver'])
        ->and($response->json('data.sales.by_departure.0.cash_collected'))->toBe(9000);
});

it('requires both confirmations before the remittance settles anything', function (): void {
    ['conductor' => $conductor, 'manager' => $manager, 'remittance' => $remittance] = onboardDeclaredRemittance();

    // Confirmation de l'agence seule : la remise reste déclarée.
    $this->withHeaders(cashOpsHeaders($manager))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm", ['amount' => 4000])
        ->assertOk()
        ->assertJsonPath('data.side', 'receiver')
        ->assertJsonPath('data.settled', false)
        ->assertJsonPath('data.awaiting', ['conductor']);

    expect(onboardTotalOutstanding())->toBe(9000)
        ->and($remittance->fresh()->status)->toBe(OnboardRemittanceStatus::Declared);

    // Confirmation du convoyeur : la remise se solde.
    $this->withHeaders(cashOpsHeaders($conductor))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm")
        ->assertOk()
        ->assertJsonPath('data.side', 'conductor')
        ->assertJsonPath('data.settled', true)
        ->assertJsonPath('data.status', 'confirmed');

    $fresh = $remittance->fresh();
    expect($fresh->status)->toBe(OnboardRemittanceStatus::Confirmed)
        ->and($fresh->conductor_confirmed_by)->toBe($conductor->id)
        ->and($fresh->receiver_confirmed_by)->toBe($manager->id)
        ->and($fresh->isFullyConfirmed())->toBeTrue();

    // Dette réelle : 9000 - 4000 confirmés.
    expect(onboardTotalOutstanding())->toBe(5000);
});

it('refuses a confirmation whose amount differs from the declared one', function (): void {
    ['conductor' => $conductor, 'remittance' => $remittance] = onboardDeclaredRemittance();

    $this->withHeaders(cashOpsHeaders($conductor))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm", ['amount' => 3500])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['amount']);

    expect($remittance->fresh()->status)->toBe(OnboardRemittanceStatus::Declared);
});

it('lets the conductor reject the declared amount and reopens the debt', function (): void {
    ['conductor' => $conductor, 'remittance' => $remittance] = onboardDeclaredRemittance();

    $this->withHeaders(cashOpsHeaders($conductor))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/reject", [
            'reason' => 'Je n’ai remis que 3 500 F, pas 4 000 F.',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected');

    $fresh = $remittance->fresh();
    expect($fresh->status)->toBe(OnboardRemittanceStatus::Rejected)
        ->and($fresh->rejection_reason)->toContain('3 500');

    // Le rejet ne compte pas : toute la dette est de nouveau disponible.
    expect(OnboardReceivable::query()->get()->sum(fn (OnboardReceivable $r): int => $r->availableAmount()))->toBe(9000);
});

it('forbids a foreign conductor from confirming or rejecting the remittance', function (): void {
    ['remittance' => $remittance] = onboardDeclaredRemittance();

    $outsider = onboardSaleUser('conductor', Agency::factory()->create()->id);

    $this->withHeaders(cashOpsHeaders($outsider))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm")
        ->assertForbidden();

    $this->withHeaders(cashOpsHeaders($outsider))
        ->postJson("/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/reject", ['reason' => 'Pas moi.'])
        ->assertForbidden();

    expect($remittance->fresh()->status)->toBe(OnboardRemittanceStatus::Declared);
});

it('prevents declaring the same cash twice while a remittance awaits confirmation', function (): void {
    ['manager' => $manager, 'conductor' => $conductor] = onboardDeclaredRemittance();

    // 9000 dus, 4000 déjà déclarés : 5000 encore déclarables, pas 6000.
    $this->withHeaders(cashOpsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 6000,
    ])->assertStatus(422)->assertJsonValidationErrors(['amount']);

    $this->withHeaders(cashOpsHeaders($manager))->postJson('/api/v1/ops/onboard-receivables/remit', [
        'conductor_uuid' => $conductor->uuid,
        'amount' => 5000,
    ])->assertCreated();
});

it('lists remittances with their confirmation state for the agency', function (): void {
    ['manager' => $manager] = onboardDeclaredRemittance();

    $response = $this->withHeaders(cashOpsHeaders($manager))
        ->getJson('/api/v1/ops/onboard-receivables/remittances?status=declared')
        ->assertOk();

    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.amount'))->toBe(4000)
        ->and($response->json('data.0.declared_by.name'))->not->toBeNull()
        ->and($response->json('data.0.awaiting'))->toBe(['conductor', 'receiver']);
});

it('scopes the conductor cash report to the caller', function (): void {
    $firstAgency = Agency::factory()->create();
    $firstConductor = onboardSaleUser('conductor', $firstAgency->id);
    $firstWorld = onboardSaleWorld($firstConductor);
    $reservation = onboardHeldReservation($firstWorld['departure'], $firstConductor, $firstWorld['seats'][0], $firstWorld['stops'][0], $firstWorld['stops'][2]);
    onboardPay($firstWorld['departure'], $firstConductor, $reservation)->assertCreated();

    $secondConductor = onboardSaleUser('conductor', $firstAgency->id);

    $own = $this->withHeaders(onboardSaleHeaders($firstConductor))
        ->getJson('/api/v1/ops/conductor-cash')
        ->assertOk();

    $other = $this->withHeaders(onboardSaleHeaders($secondConductor))
        ->getJson('/api/v1/ops/conductor-cash')
        ->assertOk();

    expect($own->json('data.sales.cash_collected'))->toBe(4500)
        ->and($other->json('data.sales.cash_collected'))->toBe(0);
});
