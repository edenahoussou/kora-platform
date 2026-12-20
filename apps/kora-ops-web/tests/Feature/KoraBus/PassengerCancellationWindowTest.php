<?php

use App\Models\User;
use App\Modules\Booking\Actions\CancelReservationAction;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Ticketing\Models\Ticket;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->freezeSecond();
    $s = walletScenario();
    $s['departure']->update(['scheduled_at' => now()->addHour()]);
    $s['reservation']->update(['status' => 'ticketed']);
    walletConfirmedPayment($s['reservation'], ['wallet_amount' => 15000]);
    $this->ticket = Ticket::query()->create([
        'reservation_id' => $s['reservation']->id, 'reservation_passenger_id' => $s['passenger']->id,
        'qr_code' => 'QR-'.Str::random(24), 'short_code' => Str::upper(Str::random(6)),
        'status' => 'issued', 'issued_at' => now(),
    ]);
    $this->scenario = $s;
    $this->url = '/api/v1/bookings/'.$s['reservation']->uuid;
    Sanctum::actingAs($s['user']);
});

it('rejects a closed cancellation window before any financial or seat mutation', function (string $reason, bool $partial): void {
    $s = $this->scenario;
    $departure = $s['departure'];
    match ($reason) {
        'boarding', 'departed', 'arrived' => $departure->update(['status' => $reason]),
        'boarding_started_at', 'departed_at', 'arrived_at' => $departure->update([$reason => now()]),
        'deadline' => $departure->update(['scheduled_at' => now()]),
        'past' => $departure->update(['scheduled_at' => now()->subMinute()]),
        'used' => $this->ticket->update(['status' => 'used']),
        'boarded' => $s['segment']->update(['status' => 'boarded']),
        'second leg' => (function () use ($departure, $s): void {
            $other = $departure->replicate(['uuid']);
            $other->fill(['scheduled_at' => now()->addHours(2), 'boarding_started_at' => now()])->saveOrFail();
            $s['segment']->replicate(['uuid'])->fill(['leg_order' => 2, 'departure_id' => $other->id])->saveOrFail();
        })(),
    };

    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertConflict();
    expect($s['reservation']->fresh()->status->value)->toBe('ticketed')
        ->and($s['passenger']->fresh()->status)->toBe('active')
        ->and($s['segment']->fresh()->status)->toBe($s['segment']->status)
        ->and($this->ticket->fresh()->status)->toBe($this->ticket->status)
        ->and(PaymentRefund::query()->count())->toBe(0)
        ->and($s['wallet']->fresh()->cash_balance)->toBe(0);
})->with(['boarding', 'departed', 'arrived', 'boarding_started_at', 'departed_at', 'arrived_at', 'deadline', 'past', 'used', 'boarded', 'second leg'])->with([true, false]);

it('refunds once before boarding and keeps retries idempotent after the deadline', function (bool $partial): void {
    $s = $this->scenario;
    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertOk();
    $this->travel(2)->hours();
    $this->postJson($url)->assertOk();
    expect(PaymentRefund::query()->count())->toBe(1)
        ->and($s['wallet']->fresh()->cash_balance)->toBe(15000);
})->with([true, false]);

it('keeps a cancelled departure refundable even after boarding opened', function (bool $partial): void {
    $s = $this->scenario;
    $s['departure']->update([
        'status' => 'cancelled',
        'boarding_started_at' => now()->subHour(),
        'scheduled_at' => now()->subDay(),
    ]);

    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertOk();
    expect(PaymentRefund::query()->count())->toBe(1)
        ->and($s['wallet']->fresh()->cash_balance)->toBe(15000)
        ->and($s['passenger']->fresh()->status)->toBe('cancelled');
})->with([true, false]);

it('still refuses a cancelled departure when the ticket was already used', function (bool $partial): void {
    $s = $this->scenario;
    $s['departure']->update(['status' => 'cancelled']);
    $this->ticket->update(['status' => 'used']);

    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertConflict();
    expect(PaymentRefund::query()->count())->toBe(0)
        ->and($s['wallet']->fresh()->cash_balance)->toBe(0)
        ->and($s['passenger']->fresh()->status)->toBe('active');
})->with([true, false]);

it('does not grant a passenger the finance exception through the internal refund flag', function (): void {
    $s = $this->scenario;
    $s['departure']->update(['boarding_started_at' => now()]);
    expect(fn () => app(CancelReservationAction::class)->cancel($s['reservation'], $s['user'], true))
        ->toThrow(HttpException::class);
    expect(PaymentRefund::query()->count())->toBe(0);
});

it('limits passenger cancellation to bookings created or paid by that account', function (bool $partial): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Sanctum::actingAs(User::factory()->create()->assignRole('passenger'));
    $url = $this->url.($partial ? '/passengers/'.$this->scenario['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertForbidden();
    expect(PaymentRefund::query()->count())->toBe(0);
})->with([true, false]);

it('closes cancellation at the local departure second without a scheduled timestamp', function (int $offset, int $status, bool $partial): void {
    $s = $this->scenario;
    $departure = now('Africa/Porto-Novo')->setTime(14, 0);
    $s['departure']->update([
        'scheduled_at' => null,
        'departure_timezone' => 'Africa/Porto-Novo',
        'departure_date' => $departure->toDateString(),
        'departure_time' => $departure->toTimeString(),
    ]);
    $this->travelTo($departure->copy()->addSeconds($offset));

    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertStatus($status);
    expect(PaymentRefund::query()->count())->toBe($status === 200 ? 1 : 0)
        ->and($s['wallet']->fresh()->cash_balance)->toBe($status === 200 ? 15000 : 0);
})->with([
    'one second before' => [-1, 200],
    'exact departure' => [0, 409],
    'one second after' => [1, 409],
])->with([true, false]);

it('allows either owner or a third party with both global permissions to cancel', function (string $profile, array $permissions, int $status, bool $partial): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $s = $this->scenario;
    $creator = User::factory()->create();
    $s['reservation']->update(['created_by_user_id' => $creator->getKey()]);
    $actor = match ($profile) {
        'creator' => $creator,
        'payer' => $s['user'],
        'third party' => User::factory()->create()->givePermissionTo($permissions),
    };
    Sanctum::actingAs($actor);

    $url = $this->url.($partial ? '/passengers/'.$s['passenger']->uuid : '').'/cancel';
    $this->postJson($url)->assertStatus($status);
    expect(PaymentRefund::query()->count())->toBe($status === 200 ? 1 : 0)
        ->and($s['wallet']->fresh()->cash_balance)->toBe($status === 200 ? 15000 : 0);
})->with([
    'creator only' => ['creator', [], 200],
    'payer only' => ['payer', [], 200],
    'cancel only' => ['third party', ['bookings.cancel'], 403],
    'view only' => ['third party', ['bookings.view'], 403],
    'view and cancel' => ['third party', ['bookings.view', 'bookings.cancel'], 200],
])->with([true, false]);
