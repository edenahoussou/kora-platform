<?php

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\IdentityAccess\Models\TerminalSession;
use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Arr;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/** @return array{0: User, 1: Reservation, 2: array{status: string, tickets: string, pdf: string}} */
function legacySale(string $role): array
{
    $seller = onboardSaleUser($role);
    $counter = $role !== 'conductor';
    if ($counter) {
        onboardCashSession($seller);
    }
    $world = onboardSaleWorld($seller, $counter ? 'scheduled' : 'departed');
    if ($counter) {
        $world['departure']->update(['departure_date' => now()->addDay()->toDateString()]);
    }
    $uuid = onboardHeldReservation($world['departure'], $seller, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $seller, $uuid)->assertCreated();
    $booking = Reservation::whereUuid($uuid)->sole();

    return [$seller, $booking, [
        'status' => "/api/v1/bookings/$uuid",
        'tickets' => "/api/v1/bookings/$uuid/tickets",
        'pdf' => '/api/v1/tickets/'.$booking->tickets()->sole()->uuid.'/pdf',
    ]];
}

/**
 * Headers of a device whose OPS session is open, as it always is after a sale:
 * the test case only opens it for `ops/*` addresses.
 *
 * @return array<string, string>
 */
function sellerDevice(User $seller, Reservation $booking): array
{
    $headers = onboardSaleHeaders($seller);
    test()->getJson("/api/v1/ops/bookings/$booking->uuid", $headers);

    return $headers;
}

function mockTicketPdf(int $times): void
{
    $generator = Mockery::mock(GenerateTicketPdfAction::class);
    $generator->shouldReceive('execute')->times($times)->andReturn(['content' => '%PDF-test', 'filename' => 'test.pdf']);
    app()->instance(GenerateTicketPdfAction::class, $generator);
}

it('serves the seller on the addresses called by installed apps', function (string $role): void {
    [$seller, $booking, $urls] = legacySale($role);
    mockTicketPdf(1);
    $headers = sellerDevice($seller, $booking);

    $this->getJson($urls['status'], $headers)->assertOk()->assertJsonPath('data.status', $booking->status->value);
    $this->getJson($urls['tickets'], $headers)->assertOk()->assertJsonPath('data.0.uuid', $booking->tickets()->sole()->uuid);
    $this->get($urls['pdf'], $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect(Activity::query()->where('event', 'sold_ticket_downloaded')->sole()->causer_id)->toBe($seller->id);
    // Reading a sold ticket never makes the seller its owner.
    $this->getJson('/api/v1/tickets', $headers)->assertOk()->assertJsonCount(0, 'data');
})->with(['agency_agent', 'agency_manager', 'conductor']);

it('gives the conductor nothing but the sale status', function (): void {
    [$seller, $booking, $urls] = legacySale('conductor');

    $this->getJson($urls['status'], sellerDevice($seller, $booking))
        ->assertExactJson(['data' => ['uuid' => $booking->uuid, 'status' => $booking->status->value]]);
});

it('refuses tickets without proof of a personal sale', function (string $role, string $case): void {
    [$seller, $booking, $urls] = legacySale($role);
    mockTicketPdf(0);
    match ($case) {
        'colleague' => $seller = onboardSaleUser($role, $seller->agency_id),
        'transfer' => $seller->update(['agency_id' => Agency::factory()->create()->id]),
        'pending' => $booking->payments()->update(['status' => 'pending', 'confirmed_at' => null]),
        'partner' => $seller = onboardSaleUser('kora_point_agent', $seller->agency_id),
    };
    $headers = sellerDevice($seller, $booking);

    $this->getJson($urls['tickets'], $headers)->assertForbidden();
    $this->getJson($urls['pdf'], $headers)->assertForbidden();
})->with(['agency_agent', 'agency_manager', 'conductor'])->with(['colleague', 'transfer', 'pending', 'partner']);

it('refuses the seller without a terminal', function (): void {
    [$seller, $booking, $urls] = legacySale('agency_agent');

    foreach (['tickets', 'pdf'] as $url) {
        $this->flushHeaders()->getJson($urls[$url], Arr::except(sellerDevice($seller, $booking), 'X-Terminal-Serial'))->assertForbidden();
    }
});

it('refuses the seller on a revoked session or a lost terminal', function (): void {
    [$seller, $booking, $urls] = legacySale('conductor');
    $headers = sellerDevice($seller, $booking);
    $this->getJson($urls['tickets'], $headers)->assertOk();
    $this->autoOpenOpsSession = false;

    TerminalSession::query()->update(['revoked_at' => now(), 'revoked_reason' => 'replaced']);
    $this->getJson($urls['pdf'], $headers)->assertUnauthorized()->assertJsonPath('error.code', 'session_revoked');

    TerminalP501::query()->where('serial_number', 'P501-SALE-02')->update(['status' => 'lost']);
    $this->getJson($urls['pdf'], $headers)->assertForbidden()->assertJsonPath('error.code', 'terminal_lost');
});

it('shares one download quota between the old and the new address', function (): void {
    [$seller, $booking, $urls] = legacySale('conductor');
    mockTicketPdf(20);
    $headers = sellerDevice($seller, $booking);
    $new = str_replace('/api/v1/', '/api/v1/ops/', $urls['pdf']);

    foreach (range(1, 10) as $attempt) {
        $this->get($urls['pdf'], $headers)->assertOk();
        $this->get($new, $headers)->assertOk();
    }
    $this->getJson($urls['pdf'], $headers)->assertTooManyRequests();
    $this->getJson($new, $headers)->assertTooManyRequests();
});

it('leaves the passenger untouched, without terminal, audit nor quota', function (): void {
    [, $booking, $urls] = legacySale('agency_agent');
    mockTicketPdf(1);
    $passenger = User::factory()->create()->assignRole('passenger');
    $booking->update(['payer_user_id' => $passenger->id]);
    $headers = Arr::except(onboardSaleHeaders($passenger), 'X-Terminal-Serial');

    $this->flushHeaders()->getJson($urls['status'], $headers)->assertOk()->assertJsonPath('data.uuid', $booking->uuid);
    $this->getJson($urls['tickets'], $headers)->assertOk()->assertJsonCount(1, 'data');
    $this->get($urls['pdf'], $headers)->assertOk();
    expect(Activity::query()->where('event', 'sold_ticket_downloaded')->count())->toBe(0);

    $stranger = User::factory()->create()->assignRole('passenger');
    $this->getJson($urls['tickets'], onboardSaleHeaders($stranger))->assertForbidden();
    $this->getJson($urls['status'], onboardSaleHeaders($stranger))->assertForbidden();
});

it('returns the same complete ticket at payment and when it is read again', function (string $role): void {
    [$seller, $booking, $urls] = legacySale($role);
    $payment = $booking->payments()->sole();
    // Replaying the payment returns the stored sale, as a device would after a network loss.
    $paid = onboardPay($booking->segments()->firstOrFail()->departure, $seller, $booking->uuid, ['idempotency_key' => $payment->idempotency_key])
        ->assertCreated()->json('data.tickets');
    $ticket = $booking->tickets()->sole();

    expect($paid)->toHaveCount(1)
        ->and($paid[0]['uuid'])->toBe($ticket->uuid)
        ->and($paid[0]['short_code'])->toBe($ticket->short_code)
        ->and($paid[0]['status'])->toBe('issued')
        ->and($paid[0]['qr_code'])->toBe($ticket->qr_code)->not->toBeEmpty()
        ->and($paid[0]['passenger']['first_name'])->not->toBeEmpty()
        ->and($paid[0]['segments'][0]['seat_code'])->not->toBeEmpty()
        ->and($this->getJson($urls['tickets'], sellerDevice($seller, $booking))->assertOk()->json('data'))->toEqual($paid);
})->with(['agency_agent', 'agency_manager', 'conductor']);
