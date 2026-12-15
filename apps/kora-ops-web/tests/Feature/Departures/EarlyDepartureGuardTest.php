<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\Departures\Actions\ChangeDepartureStatusAction;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Exceptions\EarlyDepartureConfirmationRequired;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Settings\Settings\OperationsSettings;
use App\Modules\Tracking\Models\TrackingSession;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Garde-fou « départ anticipé » — incident POR-ABJ du 05/12/2026.
 *
 * Le con Voyeur a déclaré « parti » 1 h 33 avant l'horaire programmé : le
 * départ est passé en route, les embarquements se sont fermés, une session
 * de suivi s'est ouverte à vide et la notification « le bus est parti » est
 * partie vers tout l'équipage. Ces tests verrouillent le refus sans effet de
 * bord, la confirmation explicite et le comportement nominal inchangé.
 */
beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Mail::fake();
});

function eguardUser(string $role, ?Agency $agency = null): User
{
    $user = User::factory()->create(['agency_id' => $agency?->id]);
    $user->assignRole($role);

    return $user;
}

/** @return array<string, string> */
function eguardHeaders(User $user): array
{
    // Un second utilisateur dans le même test exige un garde vierge,
    // sinon le jeton précédent reste mémorisé et la requête part en 401.
    Auth::forgetGuards();

    return [
        'Authorization' => 'Bearer '.$user->createToken('device:field', ['*'], now()->addDay())->plainTextToken,
        'X-Terminal-Serial' => 'P501-EARLY-01',
    ];
}

function eguardDeparture(array $attributes = []): Departure
{
    $line = Line::query()->create([
        'code' => 'EG-'.Str::upper(Str::random(4)), 'name' => 'Cotonou - Porto-Novo',
        'type' => 'nationale', 'countries_crossed' => ['BJ'],
        'distance_km' => 40, 'estimated_duration_minutes' => 60, 'status' => 'active',
    ]);
    $bus = Bus::query()->create([
        'registration_number' => 'EG-BUS-'.Str::random(4),
        'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 1, 'status' => 'active',
    ]);

    return Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id,
        'departure_date' => now()->toDateString(), 'departure_time' => '23:00',
        'estimated_arrival_at' => now()->addHours(3), 'status' => 'boarding',
        ...$attributes,
    ]);
}

/** @return array{agency: Agency, conductor: User} */
function eguardWorld(): array
{
    TerminalP501::query()->create(['serial_number' => 'P501-EARLY-01']);
    $agency = Agency::factory()->create();

    return ['agency' => $agency, 'conductor' => eguardUser('conductor', $agency)];
}

function eguardSetThreshold(int $minutes): void
{
    app(OperationsSettings::class)->earlyDepartureMaxMinutes = $minutes;
}

it('refuses a departure declared far too early, without any side effect', function (): void {
    $this->freezeTime();

    $w = eguardWorld();
    $departure = eguardDeparture(['conductor_id' => $w['conductor']->id, 'scheduled_at' => now()->addHours(2)]);

    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'departed'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', EarlyDepartureConfirmationRequired::CODE)
        ->assertJsonPath('error.threshold_minutes', 30)
        ->assertJsonPath('error.minutes_early', 120)
        ->assertJsonStructure(['error' => ['code', 'message', 'scheduled_at', 'attempted_at', 'minutes_early', 'threshold_minutes']]);

    // Rien n'a bougé : ni l'état, ni l'heure de départ, ni le suivi, ni la notification.
    $fresh = Departure::query()->whereKey($departure->id)->firstOrFail();
    expect($fresh->status)->toBe(DepartureStatus::Boarding)
        ->and($fresh->departed_at)->toBeNull()
        ->and(Activity::query()->where('log_name', 'departures')->count())->toBe(0)
        ->and(OpsNotificationEvent::query()->where('type', 'departure_departed')->count())->toBe(0)
        ->and(TrackingSession::query()->where('departure_id', $departure->id)->count())->toBe(0);
});

it('accepts the same early departure once the operator has explicitly confirmed it', function (): void {
    $w = eguardWorld();
    $departure = eguardDeparture(['conductor_id' => $w['conductor']->id, 'scheduled_at' => now()->addHours(2)]);
    $declaredAt = now()->startOfSecond();

    $response = $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", [
            'status' => 'departed',
            'occurred_at' => $declaredAt->toISOString(),
            'early_departure_confirmed' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'departed');

    expect($response->json('data.departed_at'))->toBe($declaredAt->copy()->utc()->toISOString());

    $fresh = Departure::query()->whereKey($departure->id)->firstOrFail();
    expect($fresh->status)->toBe(DepartureStatus::Departed)
        ->and(Activity::query()->where('log_name', 'departures')->where('event', 'status_changed')->count())->toBe(1)
        ->and(OpsNotificationEvent::query()->where('type', 'departure_departed')->count())->toBe(1);
});

it('lets a nominal departure through without the flag, inside the tolerance window', function (): void {
    $w = eguardWorld();
    // 20 minutes d'avance : sous le seuil de 30, aucune friction pour le convoyeur.
    $departure = eguardDeparture(['conductor_id' => $w['conductor']->id, 'scheduled_at' => now()->addMinutes(20)]);

    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'departed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'departed');

    expect($departure->refresh()->status)->toBe(DepartureStatus::Departed);
});

it('reads the tolerance from the operations settings instead of a hardcoded value', function (): void {
    $w = eguardWorld();
    $departure = eguardDeparture(['conductor_id' => $w['conductor']->id, 'scheduled_at' => now()->addMinutes(90)]);

    // Seuil à 0 : même une avance d'une minute demande une confirmation.
    eguardSetThreshold(0);
    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'departed'])
        ->assertStatus(422)
        ->assertJsonPath('error.threshold_minutes', 0);

    // Seuil à 120 : la même tentative passe sans flag.
    eguardSetThreshold(120);
    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'departed'])
        ->assertOk();
});

it('keeps departed_at aligned on the declared time and never on the server clock', function (): void {
    $w = eguardWorld();
    $departure = eguardDeparture(['conductor_id' => $w['conductor']->id, 'scheduled_at' => now()->addHours(3)]);
    $declaredAt = now()->subMinutes(4)->startOfSecond();

    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", [
            'status' => 'departed',
            'occurred_at' => $declaredAt->toISOString(),
            'early_departure_confirmed' => true,
        ])
        ->assertOk();

    expect($departure->refresh()->departed_at->toISOString())->toBe($declaredAt->copy()->utc()->toISOString());
});

it('applies to the single status action, so the web screen cannot bypass it', function (): void {
    eguardWorld();
    $departure = eguardDeparture(['scheduled_at' => now()->addHours(2)]);

    expect(fn () => app(ChangeDepartureStatusAction::class)->execute($departure, DepartureStatus::Departed))
        ->toThrow(EarlyDepartureConfirmationRequired::class);

    $departure->refresh();
    expect($departure->status)->toBe(DepartureStatus::Boarding)
        ->and($departure->departed_at)->toBeNull();

    // La confirmation explicite, elle, passe par le même point unique.
    app(ChangeDepartureStatusAction::class)->execute($departure, DepartureStatus::Departed, [], true);

    expect($departure->refresh()->status)->toBe(DepartureStatus::Departed);
});

it('leaves boarding and arrival transitions untouched', function (): void {
    $w = eguardWorld();
    $departure = eguardDeparture([
        'conductor_id' => $w['conductor']->id,
        'status' => 'scheduled',
        'scheduled_at' => now()->addHours(2),
    ]);

    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'boarding'])
        ->assertOk();

    // Un départ déjà en route peut être déclaré « arrivé » sans garde-fou :
    // le périmètre Phase 1 couvre uniquement la cible « parti ».
    $departure->update(['status' => 'departed', 'departed_at' => now()->subHour()]);

    $this->withHeaders(eguardHeaders($w['conductor']))
        ->postJson("/api/v1/ops/departures/{$departure->uuid}/status", ['status' => 'arrived'])
        ->assertOk()
        ->assertJsonPath('data.status', 'arrived');
});
