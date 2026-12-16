<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Actions\AssignDepartureCrewAction;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Actions\AssignTerminalAction;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Http\Resources\AuthUserResource;
use App\Modules\IdentityAccess\Models\TerminalAssignment;
use App\Modules\IdentityAccess\Models\TerminalP501;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Database\Seeders\StoreReviewOpsAccountSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

const OPS_REVIEW_CONDUCTOR = 'ops-conductor-review@koraexpress.app';
const OPS_REVIEW_DRIVER = 'ops-driver-review@koraexpress.app';
const OPS_REVIEW_PIN = '2468';
const OPS_REVIEW_CODE = '654321';
const OPS_REVIEW_TERMINAL = 'P501-STORE-REVIEW-01';

beforeEach(function (): void {
    config([
        'services.store_review.enabled' => true,
        'services.store_review.otp_code' => OPS_REVIEW_CODE,
        'services.store_review.identifiers' => [
            'apple-review@koraexpress.app',
            'apple-review+signup@koraexpress.app',
            OPS_REVIEW_CONDUCTOR,
            OPS_REVIEW_DRIVER,
        ],
        'services.store_review.pin' => OPS_REVIEW_PIN,
        'services.store_review.ops' => [
            'conductor_identifier' => OPS_REVIEW_CONDUCTOR,
            'driver_identifier' => OPS_REVIEW_DRIVER,
            'terminal_serial' => OPS_REVIEW_TERMINAL,
        ],
    ]);

    $this->seed(KoraBusRolePermissionSeeder::class);

    $actor = User::factory()->create(['email' => 'ops.director@kora.demo']);
    $actor->assignRole(SystemRole::OperationsDirector->value);
});

it('creates dedicated OPS accounts, terminal and crew assignments idempotently', function (): void {
    $departure = storeReviewOpsDeparture();

    $this->seed(StoreReviewOpsAccountSeeder::class);
    $this->seed(StoreReviewOpsAccountSeeder::class);

    $conductor = User::query()->where('email', OPS_REVIEW_CONDUCTOR)->sole();
    $driver = User::query()->where('email', OPS_REVIEW_DRIVER)->sole();
    $terminal = TerminalP501::query()->where('serial_number', OPS_REVIEW_TERMINAL)->sole();
    $assignedDeparture = $departure->refresh();

    expect(User::query()->whereIn('email', [OPS_REVIEW_CONDUCTOR, OPS_REVIEW_DRIVER])->count())->toBe(2)
        ->and(Hash::check(OPS_REVIEW_PIN, (string) $conductor->pin_hash))->toBeTrue()
        ->and(Hash::check(OPS_REVIEW_PIN, (string) $driver->pin_hash))->toBeTrue()
        ->and($conductor->status->value)->toBe('active')
        ->and($driver->status->value)->toBe('active')
        ->and($conductor->email_verified_at)->not->toBeNull()
        ->and($driver->email_verified_at)->not->toBeNull()
        ->and($conductor->hasExactRoles([SystemRole::Conductor->value]))->toBeTrue()
        ->and($driver->hasExactRoles([SystemRole::BusDriver->value]))->toBeTrue()
        ->and($terminal->assigned_user_id)->toBe($conductor->id)
        ->and($terminal->status->value)->toBe('active')
        ->and(TerminalAssignment::query()->whereBelongsTo($terminal, 'terminal')->whereNull('unassigned_at')->count())->toBe(1)
        ->and($assignedDeparture->driver_id)->toBe($driver->id)
        ->and($assignedDeparture->conductor_id)->toBe($conductor->id);
});

it('exposes the expected terminal requirement for each dedicated role', function (): void {
    storeReviewOpsDeparture();
    $this->seed(StoreReviewOpsAccountSeeder::class);

    $conductor = User::query()->where('email', OPS_REVIEW_CONDUCTOR)->sole();
    $driver = User::query()->where('email', OPS_REVIEW_DRIVER)->sole();

    $conductorPayload = (new AuthUserResource($conductor))->resolve(Request::create('/'));
    $driverPayload = (new AuthUserResource($driver))->resolve(Request::create('/'));

    expect($conductorPayload['requires_terminal'])->toBeTrue()
        ->and($driverPayload['requires_terminal'])->toBeFalse();
});

it('opens the convoyeur terminal session and refuses the chauffeur on that terminal', function (): void {
    storeReviewOpsDeparture();
    $this->seed(StoreReviewOpsAccountSeeder::class);

    $conductor = User::query()->where('email', OPS_REVIEW_CONDUCTOR)->sole();
    $driver = User::query()->where('email', OPS_REVIEW_DRIVER)->sole();
    $conductorToken = $conductor->createToken('store-review-conductor')->plainTextToken;
    $driverToken = $driver->createToken('store-review-driver')->plainTextToken;

    $this->withToken($conductorToken)
        ->postJson('/api/v1/ops-mobile/terminal/handshake', [
            'serial_number' => OPS_REVIEW_TERMINAL,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.serial_number', OPS_REVIEW_TERMINAL)
        ->assertJsonPath('data.user.email', OPS_REVIEW_CONDUCTOR);

    Auth::forgetGuards();

    $this->withToken($driverToken)
        ->postJson('/api/v1/ops-mobile/terminal/handshake', [
            'serial_number' => OPS_REVIEW_TERMINAL,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'terminal_not_assigned');
});

it('fails before provisioning when an OPS identifier is not whitelisted', function (): void {
    config(['services.store_review.identifiers' => [OPS_REVIEW_CONDUCTOR]]);

    expect(fn () => $this->seed(StoreReviewOpsAccountSeeder::class))
        ->toThrow(RuntimeException::class, 'doit figurer dans STORE_REVIEW_IDENTIFIERS');
});

it('fails before provisioning when the review PIN is malformed', function (): void {
    config(['services.store_review.pin' => '12345']);

    expect(fn () => $this->seed(StoreReviewOpsAccountSeeder::class))
        ->toThrow(RuntimeException::class, 'STORE_REVIEW_PIN doit contenir exactement 4 chiffres');
});

it('refuses to prepare OPS review accounts in production', function (): void {
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(StoreReviewOpsAccountSeeder::class)->run(
        app(AssignTerminalAction::class),
        app(AssignDepartureCrewAction::class),
    ))
        ->toThrow(RuntimeException::class, 'réservé à staging');
});

it('rolls back the accounts when no future departure is available', function (): void {
    expect(fn () => $this->seed(StoreReviewOpsAccountSeeder::class))
        ->toThrow(RuntimeException::class, 'aucun départ futur disponible');

    expect(User::query()->whereIn('email', [OPS_REVIEW_CONDUCTOR, OPS_REVIEW_DRIVER])->count())->toBe(0)
        ->and(TerminalP501::query()->where('serial_number', OPS_REVIEW_TERMINAL)->exists())->toBeFalse();
});

it('requires explicit invocation and is not part of the default database seeder', function (): void {
    $databaseSeeder = file_get_contents(database_path('seeders/DatabaseSeeder.php'));

    expect($databaseSeeder)->not->toContain(StoreReviewOpsAccountSeeder::class);
});

function storeReviewOpsDeparture(): Departure
{
    [$line, $origin, $destination] = lineWithStops();

    $bus = Bus::query()->create([
        'registration_number' => 'BJ-OPS-'.Str::upper(Str::random(5)),
        'brand' => 'KORA',
        'model' => 'Coach',
        'seat_count' => 40,
        'status' => 'active',
    ]);

    return Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
        'scheduled_at' => now()->addDay()->setTime(8, 0),
        'departure_timezone' => 'Africa/Porto-Novo',
        'stop_times' => [
            ['stop_uuid' => $origin->uuid, 'departure_minutes' => 0, 'arrival_minutes' => null, 'timezone' => 'Africa/Porto-Novo'],
            ['stop_uuid' => $destination->uuid, 'departure_minutes' => null, 'arrival_minutes' => 240, 'timezone' => 'Africa/Porto-Novo'],
        ],
        'estimated_arrival_at' => now()->addDay()->setTime(12, 0),
        'status' => 'scheduled',
    ]);
}
