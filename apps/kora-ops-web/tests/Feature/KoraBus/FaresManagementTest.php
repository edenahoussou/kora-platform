<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\DynamicPricing\Models\ServiceClass;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Database\Seeders\KoraServiceClassSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->seed(KoraServiceClassSeeder::class);
});

it('lists fares with line, segment, service class, and price without exposing numeric ids', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    $this->actingAs(commercialDirector())
        ->get(route('fares.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('fares')
            ->where('fares.data.0.uuid', $fare->uuid)
            ->where('fares.data.0.lineCode', $line->code)
            ->where('fares.data.0.lineName', $line->name)
            ->where('fares.data.0.originName', 'Cotonou')
            ->where('fares.data.0.destinationName', 'Parakou')
            ->where('fares.data.0.serviceClassCode', 'standard')
            ->where('fares.data.0.serviceClassName', 'Standard')
            ->where('fares.data.0.baseAmount', 8500)
            ->where('fares.data.0.currency', 'XOF')
            ->where('fares.data.0.status', 'active')
            ->missing('fares.data.0.id')
            ->has('lines')
            ->where('permissions.canCreate', true));
});

it('filters fares by status and service class', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();
    $premium = ServiceClass::query()->create(['uuid' => Str::uuid()->toString(), 'code' => 'premium', 'name' => 'KORA Premium', 'sort_order' => 2]);

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $premium->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 10500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'draft',
    ]);

    $this->actingAs(commercialDirector())
        ->get(route('fares.index', ['service' => 'premium']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('fares.total', 1)
            ->where('fares.data.0.serviceClassCode', 'premium')
            ->where('fares.data.0.baseAmount', 10500));

    $this->actingAs(commercialDirector())
        ->get(route('fares.index', ['status' => 'active']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('fares.total', 1)
            ->where('fares.data.0.serviceClassCode', 'standard'));
});

it('filters fares and coverage by line UUID and either endpoint city', function (): void {
    $this->travelTo(now()->setDate(2026, 11, 27));
    [$lineA, $originA, $destinationA] = lineWithStops();
    [$lineB, $originB, $destinationB] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $lineA->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $originA->id,
        'destination_stop_id' => $destinationA->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $lineB->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $originB->id,
        'destination_stop_id' => $destinationB->id,
        'base_amount' => 12000,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    $this->actingAs(commercialDirector())
        ->get(route('fares.index', ['line' => $lineA->uuid, 'city' => 'Parakou', 'status' => 'active', 'q' => 'Parakou']))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->where('coverage', ['covered' => 2, 'uncovered' => 0, 'drafts' => 0])
            ->where('fares.total', 1)
            ->where('fares.data.0.lineCode', $lineA->code)
            ->where('fares.data.0.baseAmount', 8500));

    $this->get(route('fares.index', ['line' => $lineA->uuid, 'city' => 'Cotonou']))
        ->assertInertia(fn (Assert $page) => $page->where('fares.total', 1));

    $this->get(route('fares.index', ['line' => $lineA->uuid, 'city' => 'Natitingou']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('fares.total', 0)
            ->where('coverage.covered', 0)
            ->where('coverage.uncovered', 0));
});

it('exposes coverage for all active stop pairs, both directions and each configured class', function (): void {
    $this->travelTo(now()->setDate(2026, 11, 27));
    [$line, $origin, $destination] = lineWithStops();
    $destination->update(['stop_order' => 4]);
    foreach ([2 => 'Bohicon', 3 => 'Arrêt inactif'] as $order => $name) {
        $physical = PhysicalStop::query()->create([
            'uuid' => Str::uuid()->toString(),
            'name' => $name,
            'city' => 'Bohicon',
            'country' => 'BJ',
            'status' => 'active',
        ]);
        $stop = $origin->replicate(['uuid']);
        $stop->forceFill([
            'uuid' => Str::uuid()->toString(),
            'physical_stop_id' => $physical->id,
            'name' => $name,
            'city' => 'Bohicon',
            'stop_order' => $order,
            'status' => $order === 2 ? 'active' : 'draft',
        ])->save();

        if ($order === 2) {
            $middle = $stop;
        }
    }

    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();
    $premium = ServiceClass::query()->create(['uuid' => Str::uuid()->toString(), 'code' => 'premium', 'name' => 'KORA Premium', 'sort_order' => 2]);

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $premium->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 10500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    foreach ([
        [$origin, $middle, $standard, 'active', '2026-12-01', null],
        [$middle, $destination, $standard, 'active', '2026-08-01', '2026-10-01'],
        [$middle, $destination, $premium, 'draft', '2026-10-01', null],
    ] as [$from, $to, $class, $status, $effectiveFrom, $effectiveUntil]) {
        Fare::query()->create([
            'uuid' => Str::uuid()->toString(),
            'line_id' => $line->id,
            'service_class_id' => $class->id,
            'origin_stop_id' => $from->id,
            'destination_stop_id' => $to->id,
            'base_amount' => 3000,
            'currency' => 'XOF',
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'status' => $status,
        ]);
    }

    $director = User::factory()->create();
    $director->assignRole('operations_director');

    $this->actingAs($director)
        ->get(route('network.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('network')
            ->has('lines.0.fareCoverage', 12)
            ->where('lines.0.fareCoverage.0.destination', 'Bohicon')
            ->where('lines.0.fareCoverage.0.status', 'future')
            ->where('lines.0.fareCoverage.2.status', 'missing')
            ->where('lines.0.fareCoverage.4.origin', 'Cotonou')
            ->where('lines.0.fareCoverage.4.destination', 'Parakou')
            ->where('lines.0.fareCoverage.4.serviceClass', 'Standard')
            ->where('lines.0.fareCoverage.4.amount', 8500)
            ->where('lines.0.fareCoverage.5.direction', 'return')
            ->where('lines.0.fareCoverage.5.amount', 8500)
            ->where('lines.0.fareCoverage.6.serviceClass', 'KORA Premium')
            ->where('lines.0.fareCoverage.6.amount', 10500)
            ->where('lines.0.fareCoverage.8.status', 'expired')
            ->where('lines.0.fareCoverage.10.status', 'draft')
            ->missing('lines.0.fareCoverage.0.id'));
});

it('excludes archived fares from the network index payload', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8000,
        'currency' => 'XOF',
        'effective_from' => '2026-01-01',
        'status' => 'archived',
    ]);

    $director = User::factory()->create();
    $director->assignRole('operations_director');

    $this->actingAs($director)
        ->get(route('network.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lines.0.fareCoverage', 2)
            ->where('lines.0.fareCoverage.0.status', 'missing')
            ->where('lines.0.fareCoverage.0.serviceClass', null));
});

it('rejects unauthorized fares access for agency agents', function (): void {
    $agent = User::factory()->create();
    $agent->assignRole('agency_agent');

    $this->actingAs($agent)->get(route('fares.index'))->assertForbidden();
});

it('creates a fare in draft status with validation explicit required', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $this->actingAs(commercialDirector())->post(route('fares.store'), [
        'line_id' => $line->uuid,
        'service_class_id' => $standard->uuid,
        'origin_stop_id' => $origin->uuid,
        'destination_stop_id' => $destination->uuid,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
    ])->assertRedirect(route('fares.index', absolute: false));

    $fare = Fare::query()->where('line_id', $line->id)->firstOrFail();
    expect($fare->base_amount)->toBe(9000)
        ->and($fare->status->value)->toBe('draft')
        ->and($fare->effective_until)->toBeNull();
});

it('defaults to the standard service class when none is selected', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $this->actingAs(commercialDirector())->post(route('fares.store'), [
        'line_id' => $line->uuid,
        'origin_stop_id' => $origin->uuid,
        'destination_stop_id' => $destination->uuid,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
    ])->assertRedirect(route('fares.index', absolute: false));

    $fare = Fare::query()->where('line_id', $line->id)->firstOrFail();
    expect($fare->service_class_id)->toBe($standard->id);
});

it('rejects fare creation when origin equals destination', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $this->actingAs(commercialDirector())->post(route('fares.store'), [
        'line_id' => $line->uuid,
        'service_class_id' => $standard->uuid,
        'origin_stop_id' => $origin->uuid,
        'destination_stop_id' => $origin->uuid,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
    ])->assertSessionHasErrors('destination_stop_id');
});

it('rejects fare creation when effective_until is before effective_from', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $this->actingAs(commercialDirector())->post(route('fares.store'), [
        'line_id' => $line->uuid,
        'service_class_id' => $standard->uuid,
        'origin_stop_id' => $origin->uuid,
        'destination_stop_id' => $destination->uuid,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
        'effective_until' => '2026-08-01',
    ])->assertSessionHasErrors('effective_until');
});

it('activates a draft fare via status change', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
        'status' => 'draft',
    ]);

    $this->actingAs(commercialDirector())
        ->patch(route('fares.status', $fare), ['status' => 'active'])
        ->assertRedirect(route('fares.index', absolute: false));

    expect($fare->refresh()->status->value)->toBe('active');
});

it('archives an active fare via status change', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
        'status' => 'active',
    ]);

    $this->actingAs(commercialDirector())
        ->patch(route('fares.status', $fare), ['status' => 'archived'])
        ->assertRedirect(route('fares.index', absolute: false));

    expect($fare->refresh()->status->value)->toBe('archived');
});

it('updates a fare price and effective period', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8000,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'draft',
    ]);

    $this->actingAs(commercialDirector())->put(route('fares.update', $fare), [
        'base_amount' => 9500,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
        'effective_until' => '2026-12-31',
    ])->assertRedirect(route('fares.index', absolute: false));

    expect($fare->refresh()->base_amount)->toBe(9500)
        ->and($fare->refresh()->effective_until?->toDateString())->toBe('2026-12-31');
});

it('rejects fare creation from unauthorized agency agents', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $agent = User::factory()->create();
    $agent->assignRole('agency_agent');

    $this->actingAs($agent)->post(route('fares.store'), [
        'line_id' => $line->uuid,
        'service_class_id' => $standard->uuid,
        'origin_stop_id' => $origin->uuid,
        'destination_stop_id' => $destination->uuid,
        'base_amount' => 9000,
        'currency' => 'XOF',
        'effective_from' => '2026-09-01',
    ])->assertForbidden();
});

it('shows fare detail with segment, price, reference, versions and timeline without exposing numeric ids', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    $this->actingAs(commercialDirector())
        ->get(route('fares.show', $fare))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('fares/detail')
            ->where('fare.uuid', $fare->uuid)
            ->where('fare.reference', "TAR-{$line->code}-standard-2026-08")
            ->where('fare.lineCode', $line->code)
            ->where('fare.lineName', $line->name)
            ->where('fare.originName', 'Cotonou')
            ->where('fare.destinationName', 'Parakou')
            ->where('fare.serviceClassCode', 'standard')
            ->where('fare.serviceClassName', 'Standard')
            ->where('fare.baseAmount', 8500)
            ->where('fare.currency', 'XOF')
            ->where('fare.status', 'active')
            ->missing('fare.id')
            ->has('versions', 1)
            ->where('versions.0.uuid', $fare->uuid)
            ->where('versions.0.isCurrent', true)
            ->has('timeline')
            ->missing('serviceClasses')
            ->has('lines')
            ->where('permissions.canUpdate', true));
});

it('lists sibling fares on the same segment as versions ordered by effective_from', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $older = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 7000,
        'currency' => 'XOF',
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-07-31',
        'status' => 'archived',
    ]);

    $current = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    $this->actingAs(commercialDirector())
        ->get(route('fares.show', $current))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->has('versions', 2)
            ->where('versions.0.uuid', $older->uuid)
            ->where('versions.0.effectiveFrom', '2026-01-01')
            ->where('versions.0.isCurrent', false)
            ->where('versions.1.uuid', $current->uuid)
            ->where('versions.1.effectiveFrom', '2026-08-01')
            ->where('versions.1.isCurrent', true));
});

it('rejects unauthorized fare detail access for agency agents', function (): void {
    [$line, $origin, $destination] = lineWithStops();
    $standard = ServiceClass::query()->where('code', 'standard')->firstOrFail();

    $fare = Fare::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'service_class_id' => $standard->id,
        'origin_stop_id' => $origin->id,
        'destination_stop_id' => $destination->id,
        'base_amount' => 8500,
        'currency' => 'XOF',
        'effective_from' => '2026-08-01',
        'status' => 'active',
    ]);

    $agent = User::factory()->create();
    $agent->assignRole('agency_agent');

    $this->actingAs($agent)->get(route('fares.show', $fare))->assertForbidden();
});
