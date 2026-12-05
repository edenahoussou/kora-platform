<?php

use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\DynamicPricing\Models\ServiceClass;
use App\Modules\Payments\Models\Payment;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Database\Seeders\KoraServiceClassSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function networkManager(): User
{
    $user = User::factory()->create();
    $user->assignRole('operations_director');

    return $user;
}

function makePhysicalStop(array $attributes = []): PhysicalStop
{
    return PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'code' => 'PS-'.strtoupper(Str::random(6)),
        'name' => 'Gare test',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
        ...$attributes,
    ]);
}

function makeLine(array $attributes = []): Line
{
    return Line::query()->create([
        'uuid' => Str::uuid()->toString(),
        'code' => 'L'.strtoupper(Str::random(4)),
        'name' => 'Ligne test',
        'type' => 'nationale',
        'status' => 'active',
        ...$attributes,
    ]);
}

function makeStop(Line $line, PhysicalStop $physicalStop, int $order, array $attributes = []): Stop
{
    return Stop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'physical_stop_id' => $physicalStop->id,
        'name' => $physicalStop->name,
        'city' => $physicalStop->city,
        'country' => $physicalStop->country,
        'stop_order' => $order,
        'km_from_origin' => 0,
        'status' => 'active',
        ...$attributes,
    ]);
}

it('lists lines with stops count, physical stops catalogue and permissions without exposing numeric ids', function (): void {
    $manager = networkManager();
    $line = makeLine(['code' => 'L2', 'distance_km' => 420, 'estimated_duration_minutes' => 360]);
    $physicalStop = makePhysicalStop(['name' => 'Cotonou NM']);
    makeStop($line, $physicalStop, 1);

    $this->actingAs($manager)
        ->get(route('network.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('network')
            ->where('lines.0.uuid', $line->uuid)
            ->where('lines.0.code', 'L2')
            ->where('lines.0.type', 'nationale')
            ->where('lines.0.itinerary', 'Cotonou')
            ->where('lines.0.stopsCount', 1)
            ->where('lines.0.activeStopsCount', 1)
            ->where('lines.0.distanceKm', 420)
            ->missing('lines.0.id')
            ->where('physicalStops.0.uuid', $physicalStop->uuid)
            ->missing('physicalStops.0.id')
            ->where('permissions.canCreate', true));
});

it('creates a line with nested stops referencing existing physical stops', function (): void {
    $manager = networkManager();

    $cotonouPhysical = makePhysicalStop(['name' => 'Cotonou L5']);
    $ouidahPhysical = makePhysicalStop(['name' => 'Ouidah L5', 'city' => 'Ouidah']);

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => ' l5 ',
        'name' => 'Ligne littorale',
        'type' => 'nationale',
        'status' => 'draft',
        'distance_km' => 42,
        'estimated_duration_minutes' => 60,
        'stops' => [
            ['name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $cotonouPhysical->uuid],
            ['name' => 'Ouidah', 'city' => 'Ouidah', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 42, 'physical_stop_uuid' => $ouidahPhysical->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $line = Line::query()->where('code', 'L5')->firstOrFail();
    expect($line->name)->toBe('Ligne littorale')
        ->and($line->stops()->count())->toBe(2)
        ->and($line->stops()->orderBy('stop_order')->first()->name)->toBe('Cotonou L5');
});

it('rejects a stop whose declared city differs from the linked physical stop city', function (): void {
    $manager = networkManager();

    $cotonouPhysical = makePhysicalStop(['name' => 'Avenue de la Libération', 'city' => 'Cotonou']);

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => 'LC1',
        'name' => 'Ligne cassée',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [
            ['name' => 'Arrêt Porto Novo', 'city' => 'Porto-Novo', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $cotonouPhysical->uuid],
        ],
    ])->assertSessionHasErrors('stops.0.physical_stop_uuid');

    expect(Line::query()->where('code', 'LC1')->exists())->toBeFalse();
});

it('derives city, country and coordinates from the linked physical stop', function (): void {
    $manager = networkManager();

    $physical = makePhysicalStop([
        'name' => 'Gare de Porto-Novo',
        'city' => 'Porto-Novo',
        'country' => 'BJ',
        'latitude' => 6.4969,
        'longitude' => 2.6289,
    ]);

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => 'LC2',
        'name' => 'Ligne littorale nord',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [
            ['name' => 'Arrêt Porto Novo', 'city' => 'Porto Novo', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $physical->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $stop = Line::query()->where('code', 'LC2')->firstOrFail()->stops()->sole();
    expect($stop->city)->toBe('Porto-Novo')
        ->and($stop->country)->toBe('BJ')
        ->and((float) $stop->latitude)->toBe(6.4969)
        ->and((float) $stop->longitude)->toBe(2.6289);
});

it('creates physical stops inline for map-placed points', function (): void {
    $manager = networkManager();

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => 'L9',
        'name' => 'Ligne carte',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [
            [
                'name' => 'Carrefour Savalou',
                'city' => 'Savalou',
                'country' => 'BJ',
                'stop_order' => 1,
                'km_from_origin' => 0,
                'latitude' => 7.9282,
                'longitude' => 1.9754,
                'physical_stop' => [
                    'name' => 'Carrefour Savalou',
                    'city' => 'Savalou',
                    'country' => 'BJ',
                    'latitude' => 7.9282,
                    'longitude' => 1.9754,
                ],
            ],
            [
                'name' => 'Terminal Dassa',
                'city' => 'Dassa-Zoumè',
                'country' => 'BJ',
                'stop_order' => 2,
                'km_from_origin' => 40,
                'latitude' => 7.7548,
                'longitude' => 2.1852,
                'physical_stop' => [
                    'name' => 'Terminal Dassa',
                    'city' => 'Dassa-Zoumè',
                    'country' => 'BJ',
                    'latitude' => 7.7548,
                    'longitude' => 2.1852,
                ],
            ],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $line = Line::query()->where('code', 'L9')->firstOrFail();
    $stop = $line->stops()->orderBy('stop_order')->firstOrFail();
    $physical = $stop->physicalStop()->firstOrFail();

    expect(PhysicalStop::query()->count())->toBe(2)
        ->and($physical->name)->toBe('Carrefour Savalou')
        ->and($physical->code)->toStartWith('PS-')
        ->and($physical->status->value)->toBe('active');
});

it('reuses an existing physical stop when the map point is within ~300 meters', function (): void {
    $manager = networkManager();
    $existing = makePhysicalStop([
        'name' => 'Gare de Bohicon',
        'city' => 'Bohicon',
        'latitude' => 7.1782,
        'longitude' => 2.0667,
    ]);

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => 'L11',
        'name' => 'Ligne dédup',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [
            [
                'name' => 'gare de bohicon',
                'city' => 'bohicon',
                'country' => 'BJ',
                'stop_order' => 1,
                'km_from_origin' => 0,
                'latitude' => 7.17825,
                'longitude' => 2.06675,
                'physical_stop' => [
                    'name' => 'gare de bohicon',
                    'city' => 'Bohicon',
                    'country' => 'BJ',
                    'latitude' => 7.17825,
                    'longitude' => 2.06675,
                ],
            ],
            [
                'name' => 'Parakou',
                'city' => 'Parakou',
                'country' => 'BJ',
                'stop_order' => 2,
                'km_from_origin' => 290,
                'physical_stop_uuid' => makePhysicalStop(['name' => 'Parakou PS', 'city' => 'Parakou'])->uuid,
            ],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $line = Line::query()->where('code', 'L11')->firstOrFail();
    $firstStop = $line->stops()->orderBy('stop_order')->firstOrFail();

    expect($firstStop->physical_stop_id)->toBe($existing->id)
        ->and($firstStop->name)->toBe('Gare de Bohicon')
        ->and($firstStop->city)->toBe('Bohicon')
        ->and(PhysicalStop::query()->count())->toBe(2);
});

it('refuses to silently attach a map point to a nearby physical stop with another name', function (): void {
    makePhysicalStop(['name' => 'Gare de Bohicon', 'city' => 'Bohicon', 'latitude' => 7.1782, 'longitude' => 2.0667]);

    $this->actingAs(networkManager())->post(route('network.store'), [
        'code' => 'L15',
        'name' => 'Ligne conflit',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [[
            'name' => 'Carrefour Bohicon',
            'city' => 'Bohicon',
            'country' => 'BJ',
            'stop_order' => 1,
            'latitude' => 7.17825,
            'longitude' => 2.06675,
            'physical_stop' => ['name' => 'Carrefour Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'latitude' => 7.17825, 'longitude' => 2.06675],
        ]],
    ])->assertSessionHasErrors('stops.0.name');

    expect(Line::query()->where('code', 'L15')->exists())->toBeFalse()
        ->and(PhysicalStop::query()->count())->toBe(1);
});

it('rejects an inline physical stop duplicating a name already used in the same city', function (): void {
    makePhysicalStop([
        'name' => 'Arrêt Allada',
        'city' => 'Allada',
        'latitude' => 6.6656,
        'longitude' => 2.1505,
    ]);

    $this->actingAs(networkManager())->post(route('network.store'), [
        'code' => 'L16',
        'name' => 'Ligne doublon nom',
        'type' => 'nationale',
        'status' => 'draft',
        'stops' => [[
            'name' => 'Arrêt Allada',
            'city' => 'Allada',
            'country' => 'BJ',
            'stop_order' => 1,
            'latitude' => 6.72,
            'longitude' => 2.21,
            'physical_stop' => [
                'name' => 'arret allada',
                'city' => 'Allada',
                'country' => 'BJ',
                'latitude' => 6.72,
                'longitude' => 2.21,
            ],
        ]],
    ])->assertSessionHasErrors('stops.0.name');

    expect(Line::query()->where('code', 'L16')->exists())->toBeFalse()
        ->and(PhysicalStop::query()->count())->toBe(1);
});

it('propagates a physical stop rename to every line stop', function (): void {
    $physical = makePhysicalStop(['name' => 'Gare Jonquet']);
    $stopA = makeStop(makeLine(), $physical, 1);
    $stopB = makeStop(makeLine(), $physical, 1);

    $physical->update(['name' => 'Gare routière de Jonquet']);

    expect($stopA->refresh()->name)->toBe('Gare routière de Jonquet')
        ->and($stopB->refresh()->name)->toBe('Gare routière de Jonquet');
});

it('archives physical stops left without any line stop after a sync', function (): void {
    $line = makeLine();
    $kept = makePhysicalStop(['name' => 'Cotonou gardé']);
    $dropped = makePhysicalStop(['name' => 'Parakou retiré', 'city' => 'Parakou']);
    makeStop($line, $kept, 1);
    makeStop($line, $dropped, 2);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'stops' => [
            ['name' => 'x', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'physical_stop_uuid' => $kept->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    expect($dropped->refresh()->status->value)->toBe('archived')
        ->and($kept->refresh()->status->value)->toBe('active');
});

it('reports diverging stop labels without writing in dry run, then realigns with --apply', function (): void {
    $physical = makePhysicalStop(['name' => 'Gare de Parakou', 'city' => 'Parakou']);
    $stop = makeStop(makeLine(), $physical, 1, ['name' => 'Parakou centre']);

    $this->artisan('bus:realign-stop-labels')->assertSuccessful();
    expect($stop->refresh()->name)->toBe('Parakou centre');

    $this->artisan('bus:realign-stop-labels', ['--apply' => true])->assertSuccessful();
    expect($stop->refresh()->name)->toBe('Gare de Parakou');
});

it('creates a bidirectional line and exposes the flag in the list', function (): void {
    $manager = networkManager();

    $cotonouPhysical = makePhysicalStop(['name' => 'Cotonou L7']);
    $parakouPhysical = makePhysicalStop(['name' => 'Parakou L7', 'city' => 'Parakou']);

    $this->actingAs($manager)->post(route('network.store'), [
        'code' => 'L7',
        'name' => 'Cotonou - Parakou',
        'type' => 'nationale',
        'bidirectional' => true,
        'status' => 'active',
        'stops' => [
            ['name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $cotonouPhysical->uuid],
            ['name' => 'Parakou', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 600, 'physical_stop_uuid' => $parakouPhysical->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $line = Line::query()->where('code', 'L7')->firstOrFail();
    expect($line->bidirectional)->toBeTrue();

    $this->actingAs($manager)
        ->get(route('network.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lines.0.bidirectional', true));
});

it('defaults bidirectional to true when the field is omitted', function (): void {
    $this->actingAs(networkManager())->post(route('network.store'), [
        'code' => 'L8',
        'name' => 'Ligne par défaut',
        'type' => 'nationale',
        'status' => 'draft',
    ])->assertRedirect(route('network.index', absolute: false));

    expect(Line::query()->where('code', 'L8')->firstOrFail()->bidirectional)->toBeTrue();
});

it('rejects duplicate line codes', function (): void {
    makeLine(['code' => 'L2', 'name' => 'Existing']);

    $this->actingAs(networkManager())->post(route('network.store'), [
        'code' => 'L2',
        'name' => 'Duplicate',
        'type' => 'nationale',
        'status' => 'draft',
    ])->assertSessionHasErrors('code');
});

it('updates a line name and status', function (): void {
    $line = makeLine(['code' => 'L3', 'name' => 'Old name', 'status' => 'draft']);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'name' => 'New name',
        'status' => 'active',
    ])->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->name)->toBe('New name')
        ->and($line->refresh()->status->value)->toBe('active');
});

it('synchronizes stops on update: update in place, create, delete and re-sequence', function (): void {
    $line = makeLine(['code' => 'L6']);
    $cotonouPhysical = makePhysicalStop(['name' => 'Cotonou L6']);
    $parakouPhysical = makePhysicalStop(['name' => 'Parakou L6', 'city' => 'Parakou']);
    $bohiconPhysical = makePhysicalStop(['name' => 'Bohicon L6', 'city' => 'Bohicon']);

    $stopA = makeStop($line, $cotonouPhysical, 1, ['name' => 'Cotonou', 'city' => 'Cotonou']);
    $stopB = makeStop($line, $parakouPhysical, 2, ['name' => 'Parakou', 'city' => 'Parakou', 'km_from_origin' => 420]);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'stops' => [
            // stopB remonté en première position et renommé (update in place)
            ['uuid' => $stopB->uuid, 'name' => 'Parakou Nord', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'latitude' => 9.3372, 'longitude' => 2.6303, 'physical_stop_uuid' => $parakouPhysical->uuid],
            // nouvel arrêt inline (création physique + stop)
            ['name' => 'Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 290, 'latitude' => 7.1782, 'longitude' => 2.0667, 'physical_stop_uuid' => $bohiconPhysical->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    $ordered = $line->stops()->orderBy('stop_order')->get();

    expect($ordered)->toHaveCount(2)
        ->and($ordered[0]->uuid)->toBe($stopB->uuid)
        ->and($ordered[0]->name)->toBe('Parakou L6')
        ->and($ordered[0]->stop_order)->toBe(1)
        ->and($ordered[1]->name)->toBe('Bohicon L6')
        ->and($ordered[1]->stop_order)->toBe(2)
        ->and(Stop::withTrashed()->find($stopA->id)->trashed())->toBeTrue();
});

it('keeps sequential stop orders even when positions are unchanged', function (): void {
    $line = makeLine();
    $a = makePhysicalStop(['name' => 'Cotonou ordre']);
    $b = makePhysicalStop(['name' => 'Parakou ordre', 'city' => 'Parakou']);
    $stopA = makeStop($line, $a, 1);
    $stopB = makeStop($line, $b, 2, ['km_from_origin' => 420]);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'stops' => [
            ['uuid' => $stopA->uuid, 'name' => 'x', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $a->uuid],
            ['uuid' => $stopB->uuid, 'name' => 'x', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 420, 'physical_stop_uuid' => $b->uuid],
        ],
    ])->assertRedirect(route('network.index', absolute: false));

    expect($line->stops()->orderBy('stop_order')->pluck('stop_order')->all())
        ->toBe([1, 2]);
});

it('allows re-syncing stops after a previous sync removed a stop', function (): void {
    $line = makeLine(['code' => 'L7']);
    $cotonouPhysical = makePhysicalStop(['name' => 'Cotonou L7']);
    $parakouPhysical = makePhysicalStop(['name' => 'Parakou L7', 'city' => 'Parakou']);
    $bohiconPhysical = makePhysicalStop(['name' => 'Bohicon L7', 'city' => 'Bohicon']);

    $stopA = makeStop($line, $cotonouPhysical, 1, ['name' => 'Cotonou', 'city' => 'Cotonou']);
    $stopB = makeStop($line, $parakouPhysical, 2, ['name' => 'Parakou', 'city' => 'Parakou']);

    $payload = fn (array $stops): array => ['stops' => $stops];

    // 1ère édition : supprime stopA et ajoute Bohicon (fantôme soft-deleted en ordre décalé)
    $this->actingAs(networkManager())->put(route('network.update', $line), $payload([
        ['uuid' => $stopB->uuid, 'name' => 'Parakou', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $parakouPhysical->uuid],
        ['name' => 'Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 290, 'physical_stop_uuid' => $bohiconPhysical->uuid],
    ]))->assertRedirect(route('network.index', absolute: false));

    // 2ème édition : réordonne les arrêts restants — doit réussir malgré le fantôme
    $bohicon = $line->stops()->where('name', 'Bohicon L7')->firstOrFail();

    $this->actingAs(networkManager())->put(route('network.update', $line), $payload([
        ['uuid' => $bohicon->uuid, 'name' => 'Bohicon', 'city' => 'Bohicon', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $bohiconPhysical->uuid],
        ['uuid' => $stopB->uuid, 'name' => 'Parakou', 'city' => 'Parakou', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 290, 'physical_stop_uuid' => $parakouPhysical->uuid],
    ]))->assertRedirect(route('network.index', absolute: false));

    $ordered = $line->stops()->orderBy('stop_order')->get();

    expect($ordered)->toHaveCount(2)
        ->and($ordered[0]->uuid)->toBe($bohicon->uuid)
        ->and($ordered[1]->uuid)->toBe($stopB->uuid)
        ->and(Stop::withTrashed()->find($stopA->id)->trashed())->toBeTrue();
});

function soldSegment(Line $line, Stop $origin, Stop $destination, ?string $paymentStatus = 'confirmed', string $date = '2026-10-01'): Departure
{
    $bus = Bus::query()->create(['registration_number' => 'BUS-'.Str::random(5), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 1, 'status' => 'active']);
    $departure = Departure::query()->create(['line_id' => $line->id, 'bus_id' => $bus->id, 'departure_date' => $date, 'departure_time' => '08:00', 'status' => 'scheduled']);
    $reservation = Reservation::create(['status' => 'held', 'total_amount' => 5000, 'currency' => 'XOF', 'channel' => 'online']);
    $seat = Seat::query()->create(['bus_id' => $bus->id, 'code' => 'S1', 'type' => 'standard', 'status' => 'active']);
    ReservationSegment::create([
        'reservation_id' => $reservation->id, 'leg_order' => 1, 'departure_id' => $departure->id, 'seat_id' => $seat->id,
        'origin_stop_id' => $origin->id, 'destination_stop_id' => $destination->id,
        'origin_stop_order' => 1, 'destination_stop_order' => 2, 'status' => $paymentStatus === null ? 'held' : 'confirmed',
    ]);
    if ($paymentStatus !== null) {
        Payment::query()->create(['reservation_id' => $reservation->id, 'provider' => 'cash', 'idempotency_key' => (string) Str::uuid(), 'amount' => 5000, 'currency' => 'XOF', 'status' => $paymentStatus]);
    }

    return $departure;
}

it('rejects stop synchronization when tickets or payments exist on the line departures', function (): void {
    $line = makeLine(['code' => 'L12', 'name' => 'Avant départs']);
    $physical = makePhysicalStop(['name' => 'Cotonou L12']);
    $stop1 = makeStop($line, $physical, 1);
    $stop2 = makeStop($line, makePhysicalStop(['name' => 'Lomé L12']), 2);
    soldSegment($line, $stop1, $stop2, 'pending');

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'name' => 'Renommée',
        'stops' => [
            ['name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $physical->uuid],
        ],
    ])->assertSessionHasErrors('stops');

    // La transaction globale annule aussi la métadonnée
    expect($line->refresh()->name)->toBe('Avant départs');
});

it('allows stop synchronization on unsold departures and archives stops kept by their frozen itinerary', function (): void {
    $line = makeLine(['code' => 'L14']);
    $first = makePhysicalStop(['name' => 'Cotonou L14']);
    $stop1 = makeStop($line, $first, 1);
    $stop2 = makeStop($line, makePhysicalStop(['name' => 'Lomé L14', 'city' => 'Lomé', 'country' => 'TG']), 2, ['km_from_origin' => 150]);
    $departure = soldSegment($line, $stop1, $stop2, null);
    $departure->update(['stop_times' => [['stop_uuid' => $stop1->uuid], ['stop_uuid' => $stop2->uuid]]]);
    $other = makePhysicalStop(['name' => 'Ouidah L14', 'city' => 'Ouidah']);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'name' => 'Ligne test',
        'stops' => [
            ['uuid' => $stop1->uuid, 'name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $first->uuid],
            ['name' => 'Ouidah', 'city' => 'Ouidah', 'country' => 'BJ', 'stop_order' => 2, 'km_from_origin' => 40, 'physical_stop_uuid' => $other->uuid],
        ],
    ])->assertSessionHasNoErrors();

    $stop2->refresh();
    expect($stop2->getRawOriginal('status'))->toBe('archived')
        ->and($stop2->trashed())->toBeFalse()
        ->and($departure->refresh()->tripStops()->pluck('uuid')->all())->toBe([$stop1->uuid, $stop2->uuid])
        ->and($departure->isReturnTrip())->toBeFalse();
});

it('allows metadata update without touching stops when departures exist', function (): void {
    $line = makeLine(['code' => 'L13', 'name' => 'Nom initial']);
    $physical = makePhysicalStop(['name' => 'Cotonou L13']);
    makeStop($line, $physical, 1);

    $bus = Bus::query()->create([
        'registration_number' => 'AB-DEP-002',
        'brand' => 'KORA',
        'model' => 'Coach',
        'seat_count' => 40,
        'status' => 'active',
    ]);
    Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'departure_date' => '2026-10-02',
        'departure_time' => '09:00',
        'status' => 'scheduled',
    ]);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'name' => 'Nom mis à jour',
    ])->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->name)->toBe('Nom mis à jour')
        ->and($line->stops()->count())->toBe(1);
});

it('rejects removing a stop that is referenced by a fare', function (): void {
    $this->seed(KoraServiceClassSeeder::class);

    $line = makeLine(['code' => 'L14']);
    $originPhysical = makePhysicalStop(['name' => 'Cotonou L14']);
    $destPhysical = makePhysicalStop(['name' => 'Parakou L14', 'city' => 'Parakou']);
    $origin = makeStop($line, $originPhysical, 1);
    $destination = makeStop($line, $destPhysical, 2, ['km_from_origin' => 420]);
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 5000,
        'currency' => 'XOF',
        'effective_from' => '2026-01-01',
        'status' => 'active',
    ]);

    $this->actingAs(networkManager())->put(route('network.update', $line), [
        'stops' => [
            // destination omise mais référencée par un tarif
            ['uuid' => $origin->uuid, 'name' => 'Cotonou', 'city' => 'Cotonou', 'country' => 'BJ', 'stop_order' => 1, 'km_from_origin' => 0, 'physical_stop_uuid' => $originPhysical->uuid],
        ],
    ])->assertSessionHasErrors('stops');

    expect($destination->refresh()->trashed())->toBeFalse();
});

it('rejects unauthorized network access for agency agents', function (): void {
    $agent = User::factory()->create();
    $agent->assignRole('agency_agent');

    $this->actingAs($agent)->get(route('network.index'))->assertForbidden();
});

it('filters lines by type and builds itinerary from active stops', function (): void {
    $nationale = makeLine(['code' => 'L10', 'type' => 'nationale']);
    $cotonouPhysical = makePhysicalStop(['name' => 'Cotonou Filter NM']);
    $parakouPhysical = makePhysicalStop(['name' => 'Parakou Filter NM', 'city' => 'Parakou']);
    makeStop($nationale, $cotonouPhysical, 1);
    makeStop($nationale, $parakouPhysical, 2, ['km_from_origin' => 420]);

    makeLine(['code' => 'L20', 'name' => 'Internationale', 'type' => 'internationale']);

    $this->actingAs(networkManager())
        ->get(route('network.index', ['type' => 'nationale']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lines.0.code', 'L10')
            ->where('lines.0.itinerary', 'Cotonou → Parakou')
            ->where('lines.0.segmentsCount', 1)
            ->has('lines', 1));
});

it('updates line status between active, draft and archived', function (): void {
    $line = makeLine(['status' => 'active']);
    $manager = networkManager();

    $this->actingAs($manager)
        ->patch(route('network.status', $line), ['status' => 'draft'])
        ->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->status->value)->toBe('draft');

    $this->actingAs($manager)
        ->patch(route('network.status', $line), ['status' => 'archived'])
        ->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->status->value)->toBe('archived');
});

it('deletes a line without departures without requiring password', function (): void {
    $line = makeLine();
    $manager = networkManager();

    $this->actingAs($manager)
        ->delete(route('network.destroy', $line))
        ->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->trashed())->toBeTrue();
});

it('requires password confirmation to delete a line with departures', function (): void {
    $line = makeLine();
    $manager = networkManager();
    $bus = Bus::query()->create(['registration_number' => 'BUS-'.Str::random(4), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 1, 'status' => 'active']);
    Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => $bus->id,
        'departure_date' => '2026-09-10',
        'departure_time' => '08:00',
        'status' => 'scheduled',
    ]);

    // Sans mot de passe -> rejet 422
    $this->actingAs($manager)
        ->delete(route('network.destroy', $line))
        ->assertSessionHasErrors(['password']);

    // Avec mauvais mot de passe -> rejet 422
    $this->actingAs($manager)
        ->delete(route('network.destroy', $line), ['password' => 'wrong-password'])
        ->assertSessionHasErrors(['password']);

    // Avec bon mot de passe (défaut UserFactory: 'password') -> succès
    $this->actingAs($manager)
        ->delete(route('network.destroy', $line), ['password' => 'password'])
        ->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->trashed())->toBeTrue();
});

it('rejects deleting a line with departures when tickets or payments exist', function (): void {
    $line = makeLine();
    soldSegment($line, makeStop($line, makePhysicalStop(['name' => 'Stop 1']), 1), makeStop($line, makePhysicalStop(['name' => 'Stop 2']), 2));

    $this->actingAs(networkManager())
        ->delete(route('network.destroy', $line), ['password' => 'password'])
        ->assertSessionHasErrors(['password']);

    expect($line->refresh()->trashed())->toBeFalse();
});

it('deletes a line whose departures only carry seat holds', function (): void {
    $line = makeLine();
    $departure = soldSegment($line, makeStop($line, makePhysicalStop(['name' => 'Stop 1']), 1), makeStop($line, makePhysicalStop(['name' => 'Stop 2']), 2), null);

    $this->actingAs(networkManager())
        ->delete(route('network.destroy', $line), ['password' => 'password'])
        ->assertRedirect(route('network.index', absolute: false));

    expect($line->refresh()->trashed())->toBeTrue()
        ->and($departure->refresh()->getRawOriginal('status'))->toBe('cancelled');
});

it('lists physical stops with pagination and search', function (): void {
    makePhysicalStop(['name' => 'Gare Centrale', 'city' => 'Cotonou']);
    makePhysicalStop(['name' => 'Gare du Nord', 'city' => 'Parakou']);

    $this->actingAs(networkManager())
        ->get(route('stops.index', ['q' => 'Centrale']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('stops.data.0.name', 'Gare Centrale')
            ->has('stops.data', 1));
});

it('creates a new physical stop via stops.store', function (): void {
    $this->actingAs(networkManager())
        ->post(route('stops.store'), [
            'name' => 'Nouveau Terminal',
            'city' => 'Abomey',
            'country' => 'BJ',
            'latitude' => 7.185,
            'longitude' => 1.988,
        ])
        ->assertRedirect(route('stops.index', absolute: false));

    $stop = PhysicalStop::query()->where('name', 'Nouveau Terminal')->first();
    expect($stop)->not->toBeNull()
        ->and($stop->city)->toBe('Abomey')
        ->and((float) $stop->latitude)->toBe(7.185)
        ->and((float) $stop->longitude)->toBe(1.988);
});

it('rejects duplicate physical stops normalized on case, accents and spaces', function (): void {
    makePhysicalStop(['name' => 'Gare de Dantokpa', 'city' => 'Cotonou', 'country' => 'BJ']);

    // Variantes normalisées du même point (casse, accents, espaces) -> rejet
    $this->actingAs(networkManager())
        ->post(route('stops.store'), [
            'name' => '  gare de dantôkpa ',
            'city' => ' cotonou ',
            'country' => 'BJ',
        ])
        ->assertSessionHasErrors(['name']);

    // Renommage vers un doublon existant -> rejet aussi en édition
    $other = makePhysicalStop(['name' => 'Gare de Porto-Novo', 'city' => 'Porto-Novo', 'country' => 'BJ']);

    $this->actingAs(networkManager())
        ->put(route('stops.update', $other), [
            'name' => 'GARE DE DANTOKPA',
            'city' => 'Cotonou',
            'country' => 'BJ',
        ])
        ->assertSessionHasErrors(['name']);

    // Même nom dans une autre ville -> point différent, autorisé
    $this->actingAs(networkManager())
        ->post(route('stops.store'), [
            'name' => 'Gare de Dantokpa',
            'city' => 'Parakou',
            'country' => 'BJ',
        ])
        ->assertRedirect(route('stops.index', absolute: false));
});

it('updates a physical stop and propagates changes to line stops', function (): void {
    $physical = makePhysicalStop(['name' => 'Gare Initiale', 'city' => 'Cotonou', 'latitude' => 6.36, 'longitude' => 2.42]);
    $line = makeLine();
    $lineStop = makeStop($line, $physical, 1);

    $this->actingAs(networkManager())
        ->put(route('stops.update', $physical), [
            'name' => 'Gare Rénovée',
            'city' => 'Cotonou',
            'country' => 'BJ',
            'latitude' => 6.3712,
            'longitude' => 2.4356,
        ])
        ->assertRedirect(route('stops.index', absolute: false));

    expect($physical->refresh()->name)->toBe('Gare Rénovée')
        ->and((float) $physical->latitude)->toBe(6.3712)
        ->and($lineStop->refresh()->name)->toBe('Gare Rénovée')
        ->and((float) $lineStop->latitude)->toBe(6.3712);
});

it('refuses deleting a physical stop attached to active lines but allows when unattached', function (): void {
    $physical = makePhysicalStop(['name' => 'Gare Utilisée']);
    $line = makeLine();
    makeStop($line, $physical, 1);

    // Sans mot de passe valide -> échec 422
    $this->actingAs(networkManager())
        ->delete(route('stops.destroy', $physical), ['password' => 'wrong-password'])
        ->assertSessionHasErrors(['password']);

    // Tentative de suppression alors que rattaché -> échec 422
    $this->actingAs(networkManager())
        ->delete(route('stops.destroy', $physical), ['password' => 'password'])
        ->assertSessionHasErrors(['stop']);

    expect($physical->refresh()->trashed())->toBeFalse();

    // Suppression de la ligne -> l'arrêt n'est plus rattaché à une ligne active
    $line->delete();

    $this->actingAs(networkManager())
        ->delete(route('stops.destroy', $physical), ['password' => 'password'])
        ->assertRedirect(route('stops.index', absolute: false));

    expect($physical->refresh()->trashed())->toBeTrue();
});
