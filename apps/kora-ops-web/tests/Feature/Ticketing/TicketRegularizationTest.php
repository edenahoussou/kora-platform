<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Finance\Services\PaymentRefundRecognizer;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Payments\Data\PaymentRefundDestination;
use App\Modules\Payments\Data\PaymentRefundStatus;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Data\TicketStatus;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Data\WalletBalanceType;
use App\Modules\Wallet\Data\WalletTransactionReason;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletLedgerService;
use Carbon\CarbonImmutable;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

/**
 * @return array<string, mixed>
 */
function regularizationScenario(array $overrides = []): array
{
    test()->seed(KoraBusRolePermissionSeeder::class);

    $scenario = walletScenario(['total' => 15000]);
    $agency = Agency::query()->create([
        'code' => 'REG'.Str::upper(Str::random(4)),
        'name' => 'Agence régularisation',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);

    $actor = User::factory()->create();
    $actor->assignRole($overrides['role'] ?? 'agency_manager');
    if ($overrides['agency'] ?? true) {
        $actor->agency()->associate($agency);
        $actor->save();
    }

    $scenario['reservation']->update([
        'selling_agency_id' => $agency->id,
        'channel' => $overrides['channel'] ?? 'counter',
        'status' => ReservationStatus::Ticketed,
    ]);

    $past = $overrides['past'] ?? true;
    $scenario['departure']->update([
        'status' => $past ? DepartureStatus::Departed : DepartureStatus::Scheduled,
        'departed_at' => $past ? now() : null,
        'scheduled_at' => $past ? now()->subDays((int) ($overrides['days_ago'] ?? 2)) : now()->addDay(),
    ]);

    walletConfirmedPayment($scenario['reservation']);

    $ticket = Ticket::query()->create([
        'reservation_id' => $scenario['reservation']->id,
        'reservation_passenger_id' => $scenario['passenger']->id,
        'qr_code' => 'qr-'.Str::lower(Str::random(12)),
        'short_code' => 'KR'.Str::upper(Str::random(6)),
        'status' => TicketStatus::Issued,
        'issued_at' => now(),
    ]);

    return $scenario + compact('actor', 'agency', 'ticket');
}

/**
 * @return array{passenger: ReservationPassenger, segment: ReservationSegment, ticket: Ticket}
 */
function addRegularizationPassenger(array $scenario, int $index = 1): array
{
    $seat = Seat::query()->create([
        'bus_id' => $scenario['departure']->bus_id,
        'code' => 'R'.$index,
        'type' => 'standard',
        'sellable' => true,
        'status' => 'active',
    ]);

    $passenger = ReservationPassenger::query()->create([
        'reservation_id' => $scenario['reservation']->id,
        'status' => 'active',
        'passenger_index' => $index,
        'first_name' => 'Second',
        'last_name' => 'Voyageur',
        'phone' => '+22901970001'.$index,
    ]);

    $segment = ReservationSegment::query()->create([
        'reservation_id' => $scenario['reservation']->id,
        'reservation_passenger_id' => $passenger->id,
        'leg_order' => 1,
        'passenger_index' => $index,
        'departure_id' => $scenario['departure']->id,
        'seat_id' => $seat->id,
        'origin_stop_id' => $scenario['segment']->origin_stop_id,
        'destination_stop_id' => $scenario['segment']->destination_stop_id,
        'origin_stop_order' => $scenario['segment']->origin_stop_order,
        'destination_stop_order' => $scenario['segment']->destination_stop_order,
        'status' => 'ticketed',
    ]);

    $ticket = Ticket::query()->create([
        'reservation_id' => $scenario['reservation']->id,
        'reservation_passenger_id' => $passenger->id,
        'qr_code' => 'qr-'.Str::lower(Str::random(12)),
        'short_code' => 'KR'.Str::upper(Str::random(6)),
        'status' => TicketStatus::Issued,
        'issued_at' => now(),
    ]);

    $scenario['reservation']->update([
        'total_amount' => 30000,
        'total_snapshot' => ['passenger_allocations' => [15000, 15000]],
    ]);
    $scenario['reservation']->payments()->first()?->update(['amount' => 30000]);

    return compact('passenger', 'segment', 'ticket');
}

function regularizationPayload(array $preview, array $overrides = []): array
{
    return $overrides + [
        'quote' => $preview['quote'],
        'reason' => 'customer',
        'real_cancelled_at' => now()->subDay()->toDateString(),
        'reference' => 'REC-2026-001',
        'comment' => 'Annulation signalée après le départ.',
        'attested' => true,
    ];
}

it('regularizes a past counter ticket without moving cash', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertOk()
        ->json();

    expect($preview['amount'])->toBe(15000)
        ->and($preview['commentRequired'])->toBeFalse();

    $response = $this->postJson(
        route('tickets.regularize', $scenario['ticket']),
        regularizationPayload($preview),
    )->assertOk()->json();

    $refund = PaymentRefund::query()->where('reference', $response['reference'])->firstOrFail();
    $scenario['ticket']->refresh();
    $scenario['passenger']->refresh();
    $scenario['segment']->refresh();
    $scenario['reservation']->refresh();

    expect($refund->destination)->toBe(PaymentRefundDestination::OutOfBand)
        ->and($refund->status)->toBe(PaymentRefundStatus::Completed)
        ->and($refund->amount)->toBe(15000)
        ->and($refund->metadata['real_cancelled_at'])->toBe(now()->subDay()->toDateString())
        ->and($refund->metadata['reference'])->toBe('REC-2026-001')
        ->and($scenario['ticket']->status)->toBe(TicketStatus::Cancelled)
        ->and($scenario['passenger']->status)->toBe('cancelled')
        ->and($scenario['passenger']->refunded_amount)->toBe(15000)
        ->and($scenario['segment']->status->value)->toBe('cancelled')
        ->and($scenario['reservation']->status->value)->toBe('cancelled')
        ->and($scenario['wallet']->fresh()->cash_balance)->toBe(0)
        ->and(CashMovement::query()->count())->toBe(0);
});

it('recognizes the cancellation deduction in the current revenue period', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertOk();

    $events = app(PaymentRefundRecognizer::class)->forRange(
        CarbonImmutable::now()->startOfDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect(array_sum(array_map(fn ($event): int => $event->recognized, $events)))->toBe(15000);
});

it('refuses a departure that is still cancellable', function (): void {
    $scenario = regularizationScenario(['past' => false]);
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertConflict()
        ->assertJsonPath('message', 'Ce départ est encore annulable. Utilisez l’annulation normale.');

    expect(PaymentRefund::query()->count())->toBe(0);
});

it('refuses a used ticket', function (): void {
    $scenario = regularizationScenario();
    $scenario['ticket']->update(['status' => TicketStatus::Used]);
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertConflict();

    expect(PaymentRefund::query()->count())->toBe(0);
});

it('refuses a boarded segment', function (): void {
    $scenario = regularizationScenario();
    $scenario['segment']->update(['status' => 'boarded']);
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertConflict();

    expect(PaymentRefund::query()->count())->toBe(0);
});

it('refuses a passenger who is already refunded', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    PaymentRefund::query()->create([
        'uuid' => (string) Str::uuid(),
        'reservation_id' => $scenario['reservation']->id,
        'reservation_passenger_id' => $scenario['passenger']->id,
        'payment_id' => $scenario['reservation']->payments()->firstOrFail()->id,
        'amount' => 15000,
        'currency' => 'XOF',
        'destination' => PaymentRefundDestination::WalletCash,
        'status' => PaymentRefundStatus::Completed,
        'reference' => 'REF-OLD-'.Str::upper(Str::random(6)),
        'idempotency_key' => 'old-'.Str::uuid(),
        'completed_at' => now(),
    ]);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertConflict();
});

it('refuses a user without the regularization permission', function (): void {
    $scenario = regularizationScenario(['role' => 'conductor', 'agency' => false]);
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertForbidden();
});

it('refuses an agency manager from another agency', function (): void {
    $scenario = regularizationScenario();
    $other = Agency::query()->create([
        'code' => 'OTH'.Str::upper(Str::random(4)),
        'name' => 'Autre agence',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);
    $scenario['actor']->agency()->associate($other);
    $scenario['actor']->save();
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertForbidden();
});

it('allows a network finance user on an online ticket', function (): void {
    $scenario = regularizationScenario([
        'role' => 'daf',
        'agency' => false,
        'channel' => 'online',
    ]);
    $this->actingAs($scenario['actor']);

    $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))
        ->assertOk();
});

it('keeps the other passengers active', function (): void {
    $scenario = regularizationScenario();
    $other = addRegularizationPassenger($scenario);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertOk();

    $other['passenger']->refresh();
    $other['segment']->refresh();
    $other['ticket']->refresh();
    $scenario['reservation']->refresh();

    expect($other['passenger']->status)->toBe('active')
        ->and($other['segment']->status->value)->toBe('ticketed')
        ->and($other['ticket']->status)->toBe(TicketStatus::Issued)
        ->and($scenario['reservation']->status->value)->toBe('ticketed');
});

it('is idempotent and refuses a second regularization', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertOk();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertConflict();

    expect(PaymentRefund::query()->where('destination', PaymentRefundDestination::OutOfBand)->count())->toBe(1);
});

it('requires a comment beyond thirty days', function (): void {
    $scenario = regularizationScenario(['days_ago' => 45]);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    expect($preview['commentRequired'])->toBeTrue();

    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview, [
        'comment' => '',
    ]))->assertUnprocessable();

    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview, [
        'comment' => 'Rattrapage ancien validé par la DAF.',
    ]))->assertOk();
});

it('requires the out-of-band attestation', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();

    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview, [
        'attested' => false,
    ]))->assertUnprocessable();
});

it('regularizes a batch and reports per-ticket failures', function (): void {
    $scenario = regularizationScenario();
    $second = addRegularizationPassenger($scenario);
    $second['ticket']->update(['status' => TicketStatus::Used]);
    $this->actingAs($scenario['actor']);

    $response = $this->postJson(route('tickets.regularize-batch'), [
        'tickets' => [$scenario['ticket']->uuid, $second['ticket']->uuid],
        'reason' => 'customer',
        'real_cancelled_at' => now()->subDay()->toDateString(),
        'reference' => 'REC-LOT-1',
        'comment' => 'Rattrapage guichet.',
        'attested' => true,
    ])->assertOk()->json();

    expect($response['summary'])->toBe(['ok' => 1, 'failed' => 1])
        ->and($response['results'][0]['ok'])->toBeTrue()
        ->and($response['results'][1]['ok'])->toBeFalse()
        ->and(PaymentRefund::query()->where('destination', PaymentRefundDestination::OutOfBand)->count())->toBe(1);
});

it('corrects loyalty points on regularization', function (): void {
    $scenario = regularizationScenario();
    app(WalletLedgerService::class)->credit(
        $scenario['wallet'],
        WalletBalanceType::Points,
        150,
        WalletTransactionReason::PointsEarn,
        'earn-'.$scenario['ticket']->uuid,
        ['passenger_uuid' => $scenario['passenger']->uuid],
        $scenario['reservation'],
    );
    expect($scenario['wallet']->fresh()->points_balance)->toBe(150);
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertOk();

    expect($scenario['wallet']->fresh()->points_balance)->toBe(0)
        ->and(WalletTransaction::query()->where('reason', WalletTransactionReason::PointsCorrection->value)->exists())->toBeTrue();
});

it('offers regularization instead of refund on the ticket list for a past departure', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $this->get(route('tickets', ['past' => 1]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canRegularizeAny', true)
            ->where('regularizableCount', 1)
            ->where('tickets.data.0.canRegularize', true)
            ->where('tickets.data.0.canRefund', false));
});

it('exposes the regularization summary on the ticket list', function (): void {
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $preview = $this->getJson(route('tickets.regularize-preview', $scenario['ticket']))->assertOk()->json();
    $this->postJson(route('tickets.regularize', $scenario['ticket']), regularizationPayload($preview))->assertOk();

    $this->get(route('tickets'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.data.0.status', 'cancelled')
            ->where('tickets.data.0.regularization.realCancelledAt', now()->subDay()->format('d/m/Y'))
            ->where('tickets.data.0.regularization.amountLabel', '15 000 XOF')
            ->where('tickets.data.0.regularization.reasonLabel', 'Demande du client'));
});

it('exposes the sale date on the ticket list', function (): void {
    $this->freezeSecond();
    $scenario = regularizationScenario();
    $this->actingAs($scenario['actor']);

    $this->get(route('tickets'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.data.0.soldAtLabel', now()->format('d/m/Y H:i')));
});
