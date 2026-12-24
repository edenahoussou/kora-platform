<?php

use App\Models\User;
use App\Modules\Booking\Data\PayerType;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\IdentityAccess\Models\UserPreference;
use App\Modules\Notifications\Jobs\SendPassengerPushJob;
use App\Modules\Notifications\Jobs\SendSmsJob;
use App\Modules\Notifications\Services\FirebaseMessagingClient;
use App\Modules\Notifications\Services\SeasonGreetingAudience;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Ticketing\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-25 09:00:00', SeasonGreetingAudience::TIMEZONE));
    config(['kora.christmas_greeting_year' => '2026']);

    $settings = new IntegrationsSettings;
    $settings->conexteoEnabled = true;
    $settings->conexteoAppId = 'app-123';
    $settings->conexteoApiKey = 'secret-api-key';
    $settings->conexteoSender = 'KoraExpress';
    app()->instance(IntegrationsSettings::class, $settings);

    $firebase = Mockery::mock(FirebaseMessagingClient::class);
    $firebase->shouldReceive('isServerConfigured')->andReturn(true);
    app()->instance(FirebaseMessagingClient::class, $firebase);

    $general = new GeneralSettings;
    $general->supportCallPhone = '+229 01 97 00 00 00';
    app()->instance(GeneralSettings::class, $general);
});

function greetingTraveller(string $phone, bool $app = false, bool $push = false, bool $sms = true): User
{
    $user = User::factory()->create(['name' => 'Aïcha Bello', 'phone' => $phone, 'status' => 'active']);
    UserPreference::query()->updateOrCreate(['user_id' => $user->id], ['push_notifications' => $push, 'sms_notifications' => $sms]);

    if ($app) {
        $user->devices()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Téléphone',
            'platform' => 'android',
            'device_fingerprint_hash' => hash('sha256', $phone),
            'push_token' => 'token-'.$phone,
            'status' => 'active',
        ]);
    }

    return $user;
}

function greetingTicket(?User $payer, string $status = 'issued', ?string $issuedAt = null, ?string $phone = null, PayerType $payerType = PayerType::Personal): void
{
    $reservation = Reservation::query()->create([
        'payer_user_id' => $payer?->id,
        'payer_type' => $payerType,
        'status' => ReservationStatus::Ticketed,
        'total_amount' => 15000,
        'currency' => 'XOF',
        'channel' => 'online',
    ]);
    $passenger = ReservationPassenger::query()->create([
        'reservation_id' => $reservation->id,
        'user_id' => $payer?->id,
        'first_name' => 'Aïcha',
        'last_name' => 'Bello',
        'phone' => $phone,
        'passenger_index' => 0,
        'status' => 'active',
    ]);
    Ticket::query()->create([
        'reservation_id' => $reservation->id,
        'reservation_passenger_id' => $passenger->id,
        'qr_code' => 'QR-'.$reservation->id,
        'short_code' => 'XM-'.Str::random(8),
        'status' => $status,
        'issued_at' => $issuedAt ?? now()->subMonth(),
    ]);
}

it('greets app users in the app and everyone else by SMS, once each', function (): void {
    $withPush = greetingTraveller('+2290197000001', app: true, push: true);
    $withoutPush = greetingTraveller('+2290197000002', app: true);
    $counter = greetingTraveller('+2290197000003');
    greetingTicket($withPush);
    greetingTicket($withPush, 'used');
    greetingTicket(null, phone: '+2290197000001');
    greetingTicket($withoutPush);
    greetingTicket($counter);
    greetingTicket($counter);
    greetingTicket(null, phone: '0197000004');

    $this->artisan('passengers:christmas-greeting --send')->assertSuccessful();
    $this->artisan('passengers:christmas-greeting --send')->assertSuccessful();

    expect($withPush->notifications()->count())->toBe(1)
        ->and($withPush->notifications()->first()->data['title'])->toBe('Joyeux Noël, Aïcha !')
        ->and($withoutPush->notifications()->count())->toBe(1)
        ->and($counter->notifications()->count())->toBe(0);
    Queue::assertPushed(SendPassengerPushJob::class, fn (SendPassengerPushJob $job): bool => $job->userId === $withPush->id);
    Queue::assertNotPushed(SendPassengerPushJob::class, fn (SendPassengerPushJob $job): bool => $job->userId === $withoutPush->id);

    $sms = Queue::pushed(SendSmsJob::class);
    expect($sms->pluck('recipient')->unique()->sort()->values()->all())->toBe(['+2290197000003', '+2290197000004'])
        // A second run reuses the same key, which the job refuses once sent.
        ->and($sms->pluck('dedupeKey')->unique())->toHaveCount(2)
        ->and($sms->first()->content)->toEndWith('Support : +229 01 97 00 00 00')
        ->and(mb_strlen($sms->first()->content))->toBeLessThanOrEqual(160);
});

it('leaves out cancelled, refunded, older, company and opted-out travellers', function (): void {
    greetingTicket(greetingTraveller('+2290197000001'), 'cancelled');
    greetingTicket(greetingTraveller('+2290197000002'), 'refunded');
    greetingTicket(greetingTraveller('+2290197000003'), issuedAt: '2025-12-31 22:59:59');
    greetingTicket(greetingTraveller('+2290197000004', sms: false));
    greetingTicket(greetingTraveller('+2290197000005'), payerType: PayerType::Company);

    expect(app(SeasonGreetingAudience::class)->resolve(2026))->toBe(['app' => [], 'sms' => [], 'unreachable' => 1]);
});

it('sends nothing without --send, approval, the right day or a support number', function (Closure $arrange, string $command, int $exitCode): void {
    $user = greetingTraveller('+2290197000001', app: true, push: true);
    greetingTicket($user);
    greetingTicket(greetingTraveller('+2290197000002'));
    $arrange();

    $this->artisan($command)->assertExitCode($exitCode);

    Queue::assertNothingPushed();
    expect($user->notifications()->count())->toBe(0);
})->with([
    'simulation' => [fn () => null, 'passengers:christmas-greeting', 0],
    'not approved' => [fn () => config(['kora.christmas_greeting_year' => null]), 'passengers:christmas-greeting --send', 1],
    'approved another year' => [fn () => config(['kora.christmas_greeting_year' => '2025']), 'passengers:christmas-greeting --send', 1],
    'wrong day' => [fn () => test()->travelTo(CarbonImmutable::parse('2026-12-24 20:00:00', SeasonGreetingAudience::TIMEZONE)), 'passengers:christmas-greeting --send', 1],
    'no support number' => [fn () => app(GeneralSettings::class)->supportCallPhone = null, 'passengers:christmas-greeting --send', 1],
    'no SMS provider' => [fn () => app(IntegrationsSettings::class)->conexteoEnabled = false, 'passengers:christmas-greeting --send', 1],
]);

it('is scheduled on 25 December at 09:00 in Benin', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'passengers:christmas-greeting'));

    expect($event->expression)->toBe('0 9 25 12 *')
        ->and((string) $event->timezone)->toBe('Africa/Porto-Novo')
        ->and($event->filtersPass(app()))->toBeTrue();

    config(['kora.christmas_greeting_year' => null]);
    expect($event->filtersPass(app()))->toBeFalse();
});
