<?php

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Data\DevicePlatform;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Data\UserDeviceStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\UserDevice;
use App\Modules\Notifications\Data\OpsNotificationType;
use App\Modules\Notifications\Jobs\SendOpsPushJob;
use App\Modules\Notifications\Models\OpsNotification;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Notifications\Services\OpsNotifier;
use App\Modules\Ticketing\Jobs\IssueReservationTicketsJob;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Mail::fake();
    Queue::fake();
    Carbon::setTestNow('2026-12-20 09:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Un départ vendable, un directeur commercial, un administrateur système et un
 * responsable d'agence (qui ne doit jamais recevoir l'alerte de vente).
 *
 * @return array{agency: Agency, departure: Departure, commercial: User, admin: User, outsider: User}
 */
function saleOpsWorld(): array
{
    $agency = Agency::query()->create([
        'code' => 'SALE-OPS',
        'name' => 'Agence Vente OPS',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);

    $line = Line::query()->create([
        'code' => 'SALE-L1',
        'name' => 'Cotonou - Parakou',
        'countries_crossed' => ['BJ'],
        'distance_km' => 450,
        'estimated_duration_minutes' => 360,
        'status' => 'active',
    ]);

    $originPhysical = PhysicalStop::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Cotonou Sale OPS',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);
    $origin = Stop::query()->create([
        'line_id' => $line->id,
        'physical_stop_id' => $originPhysical->id,
        'name' => 'Cotonou',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'stop_order' => 1,
        'km_from_origin' => 0,
        'status' => 'active',
    ]);
    $destinationPhysical = PhysicalStop::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Parakou Sale OPS',
        'city' => 'Parakou',
        'country' => 'BJ',
        'status' => 'active',
    ]);
    $destination = Stop::query()->create([
        'line_id' => $line->id,
        'physical_stop_id' => $destinationPhysical->id,
        'name' => 'Parakou',
        'city' => 'Parakou',
        'country' => 'BJ',
        'stop_order' => 2,
        'km_from_origin' => 450,
        'status' => 'active',
    ]);

    $bus = Bus::query()->create([
        'registration_number' => 'SALE-BUS',
        'brand' => 'KORA',
        'model' => 'Coach',
        'seat_count' => 1,
        'status' => 'active',
    ]);
    $seat = Seat::query()->create([
        'bus_id' => $bus->id,
        'code' => '1A',
        'type' => 'standard',
        'sellable' => true,
        'status' => 'active',
    ]);

    $departure = Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'departure_date' => '2026-12-21',
        'departure_time' => '08:00',
        'estimated_arrival_at' => Carbon::parse('2026-12-21 14:00'),
        'status' => 'scheduled',
    ]);

    $commercial = User::factory()->create(['agency_id' => $agency->id]);
    $commercial->assignRole(SystemRole::CommercialDirector->value);
    $admin = User::factory()->create();
    $admin->assignRole(SystemRole::SystemAdmin->value);
    $outsider = User::factory()->create(['agency_id' => $agency->id]);
    $outsider->assignRole(SystemRole::AgencyManager->value);

    return compact('agency', 'departure', 'commercial', 'admin', 'outsider') + [
        'origin' => $origin,
        'destination' => $destination,
        'seat' => $seat,
    ];
}

/** @param array{agency: Agency, departure: Departure, seat: Seat, origin: Stop, destination: Stop} $world */
function saleOpsReservation(array $world, ReservationStatus $status = ReservationStatus::Paid): Reservation
{
    $reservation = Reservation::query()->create([
        'selling_agency_id' => $world['agency']->id,
        'status' => $status,
        'total_amount' => 11000,
        'currency' => 'XOF',
        'channel' => ReservationChannel::Counter->value,
        'expires_at' => now()->addMinutes(15),
    ]);

    $passenger = ReservationPassenger::query()->create([
        'reservation_id' => $reservation->id,
        'passenger_index' => 0,
        'first_name' => 'Aïcha',
        'last_name' => 'Hounkpè',
        'phone' => '+22997241806',
        'status' => 'active',
    ]);

    ReservationSegment::query()->create([
        'reservation_id' => $reservation->id,
        'reservation_passenger_id' => $passenger->id,
        'departure_id' => $world['departure']->id,
        'seat_id' => $world['seat']->id,
        'origin_stop_id' => $world['origin']->id,
        'destination_stop_id' => $world['destination']->id,
        'origin_stop_order' => $world['origin']->stop_order,
        'destination_stop_order' => $world['destination']->stop_order,
        'status' => ReservationSegmentStatus::Paid,
    ]);

    return $reservation;
}

it('publishes the sale alert to commercial directors and system administrators only', function (): void {
    $world = saleOpsWorld();
    $reservation = saleOpsReservation($world);
    UserDevice::query()->create([
        'user_id' => $world['commercial']->id,
        'name' => 'Navigateur Web',
        'platform' => DevicePlatform::Web,
        'device_fingerprint_hash' => hash('sha256', Str::uuid()->toString()),
        'push_token' => 'web-token',
        'status' => UserDeviceStatus::Active,
    ]);

    app()->call([new IssueReservationTicketsJob($reservation->id), 'handle']);

    $event = OpsNotificationEvent::query()
        ->where('type', OpsNotificationType::TicketSaleCompleted->value)
        ->sole();

    expect($event->dedupe_key)->toBe('ticket_sale_completed:'.$reservation->uuid)
        ->and($event->title)->toBe('Nouveau billet vendu')
        ->and($event->data['reservation_uuid'])->toBe($reservation->uuid)
        ->and($event->data['departure_uuid'])->toBe($world['departure']->uuid)
        ->and($event->data)->not->toHaveKey('total_amount')
        ->and($event->message)->not->toContain('11 000')
        ->and(OpsNotification::query()->where('event_id', $event->id)->where('user_id', $world['commercial']->id)->count())->toBe(1)
        ->and(OpsNotification::query()->where('event_id', $event->id)->where('user_id', $world['admin']->id)->count())->toBe(1)
        ->and(OpsNotification::query()->where('event_id', $event->id)->where('user_id', $world['outsider']->id)->count())->toBe(0);

    Queue::assertPushed(SendOpsPushJob::class);
});

it('never duplicates the sale alert when the issuance job or the notifier is replayed', function (): void {
    $world = saleOpsWorld();
    $reservation = saleOpsReservation($world);

    app()->call([new IssueReservationTicketsJob($reservation->id), 'handle']);
    app()->call([new IssueReservationTicketsJob($reservation->id), 'handle']);
    app(OpsNotifier::class)->ticketSaleCompleted($reservation->fresh());

    expect(OpsNotificationEvent::query()->where('type', OpsNotificationType::TicketSaleCompleted->value)->count())->toBe(1)
        ->and(OpsNotification::query()->where('user_id', $world['commercial']->id)->count())->toBe(1)
        ->and(OpsNotification::query()->where('user_id', $world['admin']->id)->count())->toBe(1);
});

it('does not alert when the payment has not issued tickets yet', function (): void {
    $world = saleOpsWorld();
    $reservation = saleOpsReservation($world, ReservationStatus::Held);

    app()->call([new IssueReservationTicketsJob($reservation->id), 'handle']);

    expect(OpsNotificationEvent::query()->where('type', OpsNotificationType::TicketSaleCompleted->value)->count())->toBe(0);
});
