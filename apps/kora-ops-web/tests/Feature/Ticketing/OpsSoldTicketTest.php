<?php

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Cash\Models\CashSession;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\IdentityAccess\Models\TerminalSession;
use App\Modules\Ticketing\Actions\GenerateTicketPdfAction;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function soldTicketFixture(string $role = 'conductor'): array
{
    $seller = onboardSaleUser($role);
    $counter = $role !== 'conductor';
    if ($counter) {
        onboardCashSession($seller);
    }
    $world = onboardSaleWorld($seller, $counter ? 'scheduled' : 'departed');
    $departure = $world['departure'];
    if ($counter) {
        $departure->update(['departure_date' => now()->addDay()->toDateString()]);
    }
    $uuid = onboardHeldReservation($departure, $seller, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    onboardPay($departure, $seller, $uuid)->assertCreated();
    $booking = Reservation::whereUuid($uuid)->sole();

    return [$seller, $booking, $booking->tickets()->sole()];
}

it('reads only sale status and issued tickets and downloads the PDF without passenger ownership', function (string $role) {
    [$seller,$booking,$ticket] = soldTicketFixture($role);
    $headers = onboardSaleHeaders($seller);
    $this->getJson("/api/v1/ops/bookings/$booking->uuid", $headers)->assertExactJson(['data' => ['uuid' => $booking->uuid, 'status' => $booking->status->value]]);
    $this->getJson("/api/v1/ops/bookings/$booking->uuid/tickets", $headers)->assertOk()->assertJsonPath('data.0.uuid', $ticket->uuid)->assertHeader('Cache-Control', 'no-store, private');
    $this->mock(GenerateTicketPdfAction::class)->shouldReceive('execute')->once()->andReturn(['content' => '%PDF-test', 'filename' => 'test.pdf']);
    $this->get("/api/v1/ops/tickets/$ticket->uuid/pdf", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson("/api/v1/bookings/$booking->uuid/tickets", $headers)->assertForbidden();
    $this->getJson("/api/v1/tickets/$ticket->uuid/pdf", $headers)->assertForbidden();
})->with(['agency_agent', 'agency_manager', 'conductor']);

it('denies access without proof of a personal sale', function (string $case) {
    [$seller,$booking,$ticket] = soldTicketFixture();
    match ($case) {
        'peer' => $seller = onboardSaleUser('conductor', $seller->agency_id),
        'transfer' => $seller->update(['agency_id' => Agency::factory()->create()->id]),
        'failed' => $booking->payments()->update(['status' => 'failed']),
        'unresolved' => $booking->payments()->update(['failure_code' => 'unresolved']),
        'online' => $booking->update(['channel' => 'online']),
        'other' => $seller = onboardSaleUser('conductor'),
    };
    $headers = onboardSaleHeaders($seller);
    foreach (["bookings/$booking->uuid", "bookings/$booking->uuid/tickets", "tickets/$ticket->uuid/pdf"] as $path) {
        $this->getJson("/api/v1/ops/$path", $headers)->assertForbidden();
    }
})->with(['peer', 'transfer', 'failed', 'unresolved', 'online', 'other']);

it('requires a terminal session and valid UUIDs', function () {
    [$seller,$booking,$ticket] = soldTicketFixture();
    $headers = onboardSaleHeaders($seller);
    $this->getJson('/api/v1/ops/bookings/bad/tickets', $headers)->assertNotFound();
    $this->getJson('/api/v1/ops/tickets/bad/pdf', $headers)->assertNotFound();
    $this->autoOpenOpsSession = false;
    $this->getJson("/api/v1/ops/bookings/$booking->uuid", onboardSaleHeaders($seller))->assertUnauthorized()->assertJsonPath('error.code', 'session_not_opened');
});

it('refuses invalidated PDFs', function (string $status) {
    [$seller,$booking,$ticket] = soldTicketFixture();
    $ticket->update(['status' => $status]);
    $this->getJson("/api/v1/ops/tickets/$ticket->uuid/pdf", onboardSaleHeaders($seller))->assertStatus(422)->assertJsonPath('error.code', 'ticket_pdf_unavailable');
})->with(['cancelled', 'refunded']);

it('refreshes only the original terminal creator status before payment without granting ticket access', function () {
    $seller = onboardSaleUser('conductor');
    $world = onboardSaleWorld($seller);
    $uuid = onboardHeldReservation($world['departure'], $seller, $world['seats'][0], $world['stops'][0], $world['stops'][2]);
    $url = "/api/v1/ops/bookings/$uuid";
    $headers = onboardSaleHeaders($seller);
    $this->getJson($url, $headers)->assertOk()->assertExactJson(['data' => ['uuid' => $uuid, 'status' => 'held']]);
    $this->getJson("$url/tickets", $headers)->assertForbidden();
    $this->getJson($url, onboardSaleHeaders(onboardSaleUser('conductor', $seller->agency_id)))->assertForbidden();
});

it('authorizes the cashier rather than the creator on assisted sales', function () {
    [$seller, $booking, $ticket] = soldTicketFixture('agency_agent');
    $creator = onboardSaleUser('agency_agent', $seller->agency_id);
    $booking->update(['created_by_user_id' => $creator->id]);
    $url = "/api/v1/ops/bookings/$booking->uuid/tickets";
    $this->getJson($url, onboardSaleHeaders($seller))->assertOk();
    $this->getJson($url, onboardSaleHeaders($creator))->assertForbidden();
});

it('ignores a failed attempt by a colleague and trusts the confirmed payment', function () {
    [$seller, $booking, $ticket] = soldTicketFixture('agency_agent');
    $colleague = onboardSaleUser('agency_agent', $seller->agency_id);
    $booking->update(['created_by_user_id' => $colleague->id]);
    $failed = $booking->payments()->sole()->replicate();
    $failed->forceFill([
        'uuid' => (string) Str::uuid(),
        'idempotency_key' => (string) Str::uuid(),
        'verified_by' => $colleague->id,
        'status' => 'failed',
        'confirmed_at' => null,
    ])->save();

    $this->getJson("/api/v1/ops/bookings/$booking->uuid/tickets", onboardSaleHeaders($seller))->assertOk();
    $this->getJson("/api/v1/ops/bookings/$booking->uuid/tickets", onboardSaleHeaders($colleague))->assertForbidden();
    $this->getJson("/api/v1/ops/tickets/$ticket->uuid/pdf", onboardSaleHeaders($colleague))->assertForbidden();
});

it('refuses a pending payment', function () {
    [$seller, $booking, $ticket] = soldTicketFixture();
    $booking->payments()->update(['status' => 'pending', 'confirmed_at' => null]);

    $this->getJson("/api/v1/ops/bookings/$booking->uuid/tickets", onboardSaleHeaders($seller))->assertForbidden();
    $this->getJson("/api/v1/ops/tickets/$ticket->uuid/pdf", onboardSaleHeaders($seller))->assertForbidden();
});

it('refuses a seller who no longer has an agency or a required permission', function (string $case) {
    [$seller, $booking, $ticket] = soldTicketFixture();
    match ($case) {
        'agency' => $seller->update(['agency_id' => null]),
        default => Role::findByName('conductor', 'web')->revokePermissionTo($case),
    };

    foreach (["bookings/$booking->uuid", "bookings/$booking->uuid/tickets", "tickets/$ticket->uuid/pdf"] as $path) {
        $this->getJson("/api/v1/ops/$path", onboardSaleHeaders($seller))->assertForbidden();
    }
})->with(['agency', 'tickets.view', 'onboard-sales.create']);

it('refuses a revoked terminal and a revoked session', function () {
    [$seller, $booking, $ticket] = soldTicketFixture();
    $url = "/api/v1/ops/tickets/$ticket->uuid/pdf";
    $headers = onboardSaleHeaders($seller);
    $this->getJson("/api/v1/ops/bookings/$booking->uuid", $headers)->assertOk();
    $this->autoOpenOpsSession = false;

    TerminalSession::query()->update(['revoked_at' => now(), 'revoked_reason' => 'replaced']);
    $this->getJson($url, $headers)->assertUnauthorized()->assertJsonPath('error.code', 'session_revoked');

    TerminalP501::query()->where('serial_number', 'P501-SALE-02')->update(['status' => 'lost']);
    $this->getJson($url, $headers)->assertForbidden()->assertJsonPath('error.code', 'terminal_lost');
});

it('reprints after the cash session is closed', function () {
    [$seller, $booking] = soldTicketFixture('agency_agent');
    CashSession::query()->where('agent_id', $seller->id)->update(['status' => 'closed', 'closed_at' => now()]);

    $this->getJson("/api/v1/ops/bookings/$booking->uuid/tickets", onboardSaleHeaders($seller))->assertOk()->assertJsonCount(1, 'data');
});

it('lists every issued ticket of a sale and hides the cancelled ones', function () {
    $seller = onboardSaleUser('conductor');
    $world = onboardSaleWorld($seller);
    $departure = $world['departure'];
    $quote = $this->withHeaders(onboardSaleHeaders($seller))->postJson("/api/v1/ops/departures/$departure->uuid/sale/quote", [
        'origin_stop_uuid' => $world['stops'][0]->uuid,
        'destination_stop_uuid' => $world['stops'][2]->uuid,
        'passenger_count' => 2,
    ])->assertCreated();
    $uuid = $this->withHeaders(onboardSaleHeaders($seller))->postJson("/api/v1/ops/departures/$departure->uuid/sale/hold", [
        'itinerary_quote_uuid' => $quote->json('data.itinerary_quote_uuid'),
        'idempotency_key' => 'onboard-hold-'.Str::uuid(),
        'payer' => ['type' => 'personal', 'phone' => '+22997000123', 'name' => 'Awa Bio'],
        'passengers' => [
            ['passenger_index' => 0, 'seat_uuid' => $world['seats'][0]->uuid],
            ['passenger_index' => 1, 'seat_uuid' => $world['seats'][1]->uuid],
        ],
    ])->assertCreated()->json('data.uuid');
    $this->withHeaders(onboardSaleHeaders($seller))->postJson("/api/v1/ops/departures/$departure->uuid/sale/$uuid/passengers", ['passengers' => [
        ['passenger_index' => 0, 'first_name' => 'Awa', 'last_name' => 'Bio', 'phone' => '+22997000100'],
        ['passenger_index' => 1, 'first_name' => 'Codjo', 'last_name' => 'Bio', 'phone' => '+22997000101'],
    ]])->assertOk();
    onboardPay($departure, $seller, $uuid)->assertCreated();

    $url = "/api/v1/ops/bookings/$uuid/tickets";
    $this->getJson($url, onboardSaleHeaders($seller))->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.passenger.first_name', 'Awa')
        ->assertJsonPath('data.1.passenger.first_name', 'Codjo');

    Reservation::whereUuid($uuid)->sole()->tickets()->oldest('id')->first()->update(['status' => 'cancelled']);
    $this->getJson($url, onboardSaleHeaders($seller))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.passenger.first_name', 'Codjo');
});

it('records successful downloads and reports a failed generation', function () {
    [$seller, $booking, $ticket] = soldTicketFixture();
    $generator = $this->mock(GenerateTicketPdfAction::class);
    $generator->shouldReceive('execute')->once()->andThrow(new RuntimeException('chromium'));
    $url = "/api/v1/ops/tickets/$ticket->uuid/pdf";

    $this->getJson($url, onboardSaleHeaders($seller))->assertStatus(500)->assertJsonPath('error.code', 'ticket_pdf_generation_failed');
    expect(Activity::query()->where('log_name', 'ticketing')->count())->toBe(0);

    $generator->shouldReceive('execute')->once()->andReturn(['content' => '%PDF-test', 'filename' => 'test.pdf']);
    $this->get($url, onboardSaleHeaders($seller))->assertOk();
    $activity = Activity::query()->where('log_name', 'ticketing')->sole();
    expect($activity->event)->toBe('sold_ticket_downloaded')
        ->and($activity->causer_id)->toBe($seller->id)
        ->and($activity->subject_id)->toBe($ticket->id)
        ->and($activity->getProperty('reservation_reference'))->toBe($booking->reference);
});

it('limits PDF downloads per seller', function () {
    [$seller, , $ticket] = soldTicketFixture();
    $this->mock(GenerateTicketPdfAction::class)->shouldReceive('execute')->times(20)->andReturn(['content' => '%PDF-test', 'filename' => 'test.pdf']);
    $headers = onboardSaleHeaders($seller);

    foreach (range(1, 20) as $attempt) {
        $this->get("/api/v1/ops/tickets/$ticket->uuid/pdf", $headers)->assertOk();
    }
    $this->getJson("/api/v1/ops/tickets/$ticket->uuid/pdf", $headers)->assertTooManyRequests();
});

it('keeps the passenger owner in control and grants no staff right to the seller', function () {
    [$seller, $booking, $ticket] = soldTicketFixture();
    $passenger = User::factory()->create();
    $passenger->assignRole('passenger');
    $booking->update(['payer_user_id' => $passenger->id]);

    $this->getJson("/api/v1/bookings/$booking->uuid/tickets", onboardSaleHeaders($passenger))->assertOk()->assertJsonPath('data.0.uuid', $ticket->uuid);
    expect($seller->can('refund', $ticket))->toBeFalse()
        ->and($seller->can('regularize', $ticket))->toBeFalse()
        ->and($seller->can('view', $booking))->toBeFalse();
});
