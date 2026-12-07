<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Models\ParcelHub;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/** Un second arrêt de la même ville (Cotonou), sur une autre ligne. */
function secondCotonouStop(): Stop
{
    $line = Line::query()->create([
        'uuid' => Str::uuid()->toString(),
        'code' => 'L'.Str::random(6),
        'name' => 'Cotonou - Natitingou',
        'type' => 'nationale',
        'status' => 'active',
    ]);

    $physical = PhysicalStop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'name' => 'Dantokpa '.Str::random(4),
        'city' => 'Cotonou',
        'country' => 'BJ',
        'status' => 'active',
    ]);

    return Stop::query()->create([
        'uuid' => Str::uuid()->toString(),
        'line_id' => $line->id,
        'physical_stop_id' => $physical->id,
        'name' => 'Cotonou Dantokpa',
        'city' => 'Cotonou',
        'country' => 'BJ',
        'stop_order' => 1,
        'km_from_origin' => 0,
        'status' => 'active',
    ]);
}

/** @return array{ops: User, agency: Agency, stop: Stop, sibling: ParcelHub} */
function counterLabelFixture(): array
{
    [$line, $originStop] = lineWithStops();
    $agency = Agency::factory()->create(['country' => 'BJ']);
    $siblingAgency = Agency::factory()->create(['country' => 'BJ']);

    // Guichet déjà actif à Cotonou, correctement libellé.
    $sibling = ParcelHub::query()->create([
        'agency_id' => $siblingAgency->id,
        'stop_id' => $originStop->id,
        'enabled' => true,
        'counter_label' => 'Guichet Dantokpa',
    ]);

    $stop = secondCotonouStop();
    $ops = User::factory()->create()->assignRole('operations_director');

    return compact('ops', 'agency', 'stop', 'sibling');
}

test('a second hub in the same city must carry a distinct counter label', function (): void {
    $fixture = counterLabelFixture();
    $this->actingAs($fixture['ops'], 'web');
    $payload = [
        'agency_uuid' => $fixture['agency']->uuid,
        'stop_uuid' => $fixture['stop']->uuid,
        'enabled' => true,
    ];

    $this->putJson('/parcels/data/hubs', $payload)
        ->assertStatus(422)
        ->assertJsonPath('message', __('parcels.counter_label_required_same_city'));

    $this->putJson('/parcels/data/hubs', $payload + ['counter_label' => 'Guichet Dantokpa'])
        ->assertStatus(422)
        ->assertJsonPath('message', __('parcels.counter_label_already_used'));

    $this->putJson('/parcels/data/hubs', $payload + ['counter_label' => 'Guichet Kowegbo'])
        ->assertOk()
        ->assertJsonPath('data.counter_label', 'Guichet Kowegbo');

    expect(ParcelHub::query()->where('stop_id', $fixture['stop']->id)->value('counter_label'))
        ->toBe('Guichet Kowegbo');
});

test('a lone hub in its city may stay without a counter label', function (): void {
    $fixture = counterLabelFixture();
    // Le guichet existant est déplacé sur une autre ville : plus d'ambiguïté.
    $fixture['sibling']->stop->update(['city' => 'Porto-Novo']);
    $this->actingAs($fixture['ops'], 'web');

    $this->putJson('/parcels/data/hubs', [
        'agency_uuid' => $fixture['agency']->uuid,
        'stop_uuid' => $fixture['stop']->uuid,
        'enabled' => true,
    ])->assertOk();
});
