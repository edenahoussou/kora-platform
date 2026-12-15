<?php

use App\Models\User;
use App\Modules\Departures\Actions\ConfirmOnboardRemittanceAction;
use App\Modules\Departures\Actions\RejectOnboardRemittanceAction;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    app(OperationsSettings::class)->onboardSalesEnabled = true;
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

    $url = "/api/v1/ops/onboard-receivables/remittances/{$remittance->uuid}/confirm";
    $this->withHeaders(cashOpsHeaders($manager))->postJson($url)->assertUnprocessable();
    $this->withHeaders(cashOpsHeaders($conductor))->postJson($url, ['amount' => 4000])->assertOk()->assertJsonPath('data.settled', false);
    $this->withHeaders(cashOpsHeaders($manager))->postJson($url)->assertUnprocessable();
    expect(onboardTotalOutstanding())->toBe(9000)
        ->and($remittance->fresh()->status)->toBe(OnboardRemittanceStatus::Declared);

    $session = onboardCashSession($manager);
    $this->withHeaders(cashOpsHeaders($manager))->postJson($url)->assertOk();
    $this->withHeaders(cashOpsHeaders($manager))->postJson($url)->assertOk()
        ->assertJsonPath('data.settled', true)
        ->assertJsonPath('data.status', 'confirmed');
    expect((int) $session->refresh()->expected_balance)->toBe(4000)->and((int) $session->ledgers()->sum('expected_balance'))->toBe(4000);
    $this->assertDatabaseCount('cash_movements', 1);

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

it('totals all remittances while displaying only the latest fifty', function (): void {
    ['conductor' => $conductor, 'remittance' => $first] = onboardDeclaredRemittance();
    foreach (range(1, 51) as $index) {
        $copy = $first->replicate(['uuid']);
        $copy->amount = 10000;
        $copy->status = OnboardRemittanceStatus::Confirmed;
        $copy->save();
    }
    $rejected = $first->replicate(['uuid']);
    $rejected->status = OnboardRemittanceStatus::Rejected;
    $rejected->save();
    $this->withHeaders(onboardSaleHeaders($conductor))->getJson('/api/v1/ops/conductor-cash')
        ->assertOk()->assertJsonCount(50, 'data.remittances')
        ->assertJsonPath('data.cash.remitted_confirmed', 510000)
        ->assertJsonPath('data.cash.declared_pending', 4000);
});

it('keeps both existing and new remittances with the original agency after transfer', function (): void {
    ['agency' => $agency, 'conductor' => $conductor, 'manager' => $manager, 'remittance' => $first] = onboardDeclaredRemittance();
    $new = Agency::factory()->create();
    $conductor->update(['agency_id' => $new->id]);
    $other = onboardSaleUser('agency_manager', $new->id);
    $path = '/api/v1/ops/onboard-receivables';
    $payload = ['conductor_uuid' => $conductor->uuid, 'amount' => 5000];
    $this->withHeaders(cashOpsHeaders($other))->postJson("$path/remit", $payload)->assertUnprocessable();
    $world = onboardSaleWorld($conductor);
    $uuid = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $uuid)->assertCreated();
    $this->withHeaders(cashOpsHeaders(onboardSaleUser('daf')))->postJson("$path/remit", $payload)->assertUnprocessable();
    $this->withHeaders(onboardSaleHeaders($conductor))->getJson('/api/v1/ops/conductor-cash')
        ->assertJsonPath('data.remittances.0.agency_uuid', $agency->uuid);
    $this->withHeaders(cashOpsHeaders($manager))->postJson("$path/remit", $payload)->assertCreated();
    expect(OnboardRemittance::query()->where('agency_id', $agency->id)->count())->toBe(2);
    $this->withHeaders(cashOpsHeaders($other))->postJson("$path/remittances/{$first->uuid}/confirm")->assertForbidden();
    onboardCashSession($manager);
    foreach (OnboardRemittance::all() as $remittance) {
        foreach ([$conductor, $manager] as $actor) {
            $this->withHeaders(cashOpsHeaders($actor))->postJson("$path/remittances/{$remittance->uuid}/confirm")->assertOk();
        }
    }
    expect(onboardTotalOutstanding())->toBe(4500);
    expect(OnboardReceivable::query()->where('agency_id', $new->id)->sole()->outstandingAmount())->toBe(4500);
});

it('rejects a stale confirmation after a competing rejection', function (): void {
    ['conductor' => $conductor, 'manager' => $manager, 'remittance' => $first] = onboardDeclaredRemittance();
    app(RejectOnboardRemittanceAction::class)->execute($manager, $first, 'Montant contesté');
    expect(fn () => app(ConfirmOnboardRemittanceAction::class)->execute($conductor, $first, 4000, null))->toThrow(ValidationException::class);
    expect($first->refresh()->status)->toBe(OnboardRemittanceStatus::Rejected);
});

it('exposes the conductor recovery board on the cash page for the agency only', function (): void {
    ['agency' => $agency, 'manager' => $manager, 'conductor' => $conductor, 'remittance' => $remittance] = onboardDeclaredRemittance();

    $page = $this->actingAs($manager)->get(route('cash'))->assertOk()->viewData('page');
    $recovery = $page['props']['recovery'];
    $row = collect($recovery['conductors'])->firstWhere('uuid', $conductor->uuid);
    expect($recovery['canManage'])->toBeTrue()
        ->and($recovery['canReceive'])->toBeTrue()
        ->and($row['cashDue'])->toBe(9000)
        ->and($row['cashPending'])->toBe(4000);

    $otherPage = $this->actingAs(onboardSaleUser('agency_manager'))->get(route('cash'))->assertOk()->viewData('page');
    expect($otherPage['props']['recovery']['conductors'])->toBe([])
        ->and($otherPage['props']['recovery']['remittances'])->toBe([]);

    $this->actingAs(onboardSaleUser('agency_agent', $agency->id))->get(route('cash'))
        ->assertInertia(fn ($page) => $page->where('recovery', null));

    onboardCashSession($manager);
    app(ConfirmOnboardRemittanceAction::class)->execute($conductor, $remittance, 4000, null);
    $this->actingAs($manager)->postJson("/cash/recovery/remittances/{$remittance->uuid}/confirm", ['amount' => 4000])->assertOk();

    $page = $this->get(route('cash'))->assertOk()->viewData('page');
    $row = collect($page['props']['recovery']['conductors'])->firstWhere('uuid', $conductor->uuid);
    expect($row['cashDue'])->toBe(5000)
        ->and($row['cashPending'])->toBe(0)
        ->and(collect($page['props']['recovery']['remittances'])->firstWhere('uuid', $remittance->uuid)['status'])->toBe('confirmed');
});

it('lists onboard tracking events in the unified cash journal', function (): void {
    ['conductor' => $conductor, 'manager' => $manager, 'remittance' => $remittance] = onboardDeclaredRemittance();

    $page = $this->actingAs($manager)->get(route('cash'))
        ->assertOk()
        ->viewData('page');

    $rows = collect($page['props']['operations']['data']);
    expect($page['props']['operations']['total'])->toBe(3)
        ->and($rows->pluck('event')->sort()->values()->all())->toBe([
            'onboard_remittance_declared',
            'onboard_sale_cash',
            'onboard_sale_cash',
        ]);

    $sale = $rows->firstWhere('event', 'onboard_sale_cash');
    expect($sale['agentName'])->toBe($conductor->name)
        ->and($sale['channel'])->toBe('onboard')
        ->and($sale['kind'])->toBe('suivi');

    $this->get(route('cash', ['nature' => 'suivi']))
        ->assertInertia(fn ($page) => $page->where('operations.total', 3));

    $this->get(route('cash', ['nature' => 'movements']))
        ->assertInertia(fn ($page) => $page->where('operations.total', 0));

    $this->get(route('cash', ['channel' => 'onboard']))
        ->assertInertia(fn ($page) => $page->where('operations.total', 3));

    $this->get(route('cash', ['q' => 'convoyeur']))
        ->assertInertia(fn ($page) => $page->where('operations.total', 3));

    onboardCashSession($manager);
    app(ConfirmOnboardRemittanceAction::class)->execute($conductor, $remittance, 4000, null);
    app(ConfirmOnboardRemittanceAction::class)->execute($manager, $remittance, null, null);

    $page = $this->get(route('cash', ['nature' => 'suivi']))->assertOk()->viewData('page');
    $statuses = collect($page['props']['operations']['data'])
        ->whereIn('event', ['onboard_remittance_declared', 'onboard_remittance_attested'])
        ->pluck('status')->unique()->values()->all();

    expect($statuses)->toBe(['posted']);
});

it('exposes onboard sale business detail for the cash journal drawer', function (): void {
    ['conductor' => $conductor, 'manager' => $manager] = onboardDeclaredRemittance();
    $receivable = OnboardReceivable::query()->orderBy('id')->firstOrFail();
    $reservation = $receivable->payment?->reservation;

    $params = [
        'operation_detail_uuid' => $receivable->uuid,
        'operation_detail_kind' => 'suivi',
        'operation_detail_event' => 'onboard_sale_cash',
    ];

    $this->actingAs($manager)->get(route('cash', $params))
        ->assertInertia(fn ($page) => $page
            ->where('operationDetail.receivable.uuid', $receivable->uuid)
            ->where('operationDetail.sale.reference', $reservation?->reference)
            ->where('operationDetail.sale.passengers.0.name', 'Awa Bio')
            ->where('operationDetail.sale.legs.0.origin.city', 'Cotonou')
            ->where('operationDetail.sale.legs.0.seatCodes.0', '1A')
            ->where('operationDetail.payment.payerName', 'Awa Bio')
            ->where('operationDetail.payment.sellerName', $conductor->name)
            ->where('operationDetail.permissions.canVerifyMomo', false));

    $foreignManager = onboardSaleUser('agency_manager');
    $this->actingAs($foreignManager)->get(route('cash', $params))
        ->assertInertia(fn ($page) => $page->where('operationDetail', null));
});

it('exposes Mobile Money verification actions for the agency manager', function (): void {
    $agency = Agency::factory()->create();
    $conductor = onboardSaleUser('conductor', $agency->id);
    $world = onboardSaleWorld($conductor);
    $reservationUuid = onboardHeldReservation($world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $reservationUuid, [
        'method' => 'mobile_money',
        'payer_phone' => '+22997000100',
        'mobile_money_network' => 'mtn_momo',
        'provider_reference' => 'MOMO-DRAWER-01',
    ])->assertCreated();

    $manager = onboardSaleUser('agency_manager', $agency->id);
    $receivable = OnboardReceivable::query()->sole();

    $this->actingAs($manager)->get(route('cash', [
        'operation_detail_uuid' => $receivable->uuid,
        'operation_detail_kind' => 'suivi',
        'operation_detail_event' => 'onboard_sale_momo',
    ]))->assertInertia(fn ($page) => $page
        ->where('operationDetail.receivable.uuid', $receivable->uuid)
        ->where('operationDetail.payment.providerReference', 'MOMO-DRAWER-01')
        ->where('operationDetail.payment.mobileMoneyNetwork', 'mtn_momo')
        ->where('operationDetail.permissions.canVerifyMomo', true)
        ->where('operationDetail.permissions.canRejectMomo', true));

    $this->actingAs($manager)->postJson("/cash/recovery/momo/{$receivable->uuid}", [
        'decision' => 'verified',
    ])->assertOk();

    $this->actingAs($manager)->get(route('cash', [
        'operation_detail_uuid' => $receivable->uuid,
        'operation_detail_kind' => 'suivi',
        'operation_detail_event' => 'onboard_momo_verified',
    ]))->assertInertia(fn ($page) => $page
        ->where('operationDetail.receivable.verificationStatus', 'verified')
        ->where('operationDetail.permissions.canVerifyMomo', false)
        ->where('operationDetail.permissions.canRejectMomo', false));
});

it('exposes remittance detail and receive permission only when reception is possible', function (): void {
    ['conductor' => $conductor, 'manager' => $manager, 'remittance' => $remittance] = onboardDeclaredRemittance();
    $params = [
        'operation_detail_uuid' => $remittance->uuid,
        'operation_detail_kind' => 'suivi',
        'operation_detail_event' => 'onboard_remittance_attested',
    ];

    $this->actingAs($manager)->get(route('cash', $params))
        ->assertInertia(fn ($page) => $page
            ->where('operationDetail.remittance.uuid', $remittance->uuid)
            ->where('operationDetail.remittance.amount', 4000)
            ->where('operationDetail.permissions.canReceiveRemittance', false)
            ->where('operationDetail.permissions.canRejectRemittance', true)
            ->has('operationDetail.remittance.allocations', 1));

    onboardCashSession($manager);
    app(ConfirmOnboardRemittanceAction::class)->execute($conductor, $remittance, 4000, null);

    $this->actingAs($manager)->get(route('cash', $params))
        ->assertInertia(fn ($page) => $page
            ->where('operationDetail.permissions.canReceiveRemittance', true));
});
