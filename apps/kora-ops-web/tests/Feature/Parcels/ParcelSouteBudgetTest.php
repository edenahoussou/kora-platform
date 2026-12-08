<?php

use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->withoutVite();
});

it('shows an unconfigured soute on the departure detail and lets ops set it', function (): void {
    $fixture = apiParcelScenario();
    $departure = $fixture['departure'];
    $this->actingAs($fixture['ops'], 'web');

    // Sans ligne parcel_soute_budgets, la fiche départ dit explicitement que
    // la soute n'est pas configurée au lieu de laisser l'agent deviner.
    $this->get('/departures/'.$departure->uuid)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('parcelSoute.capacity_grams', null)
            ->where('parcelSoute.reserved_grams', 0)
            ->where('parcelSoute.remaining_grams', null)
            ->where('parcelSoute.can_configure', true));

    $this->putJson('/parcels/data/departures/'.$departure->uuid.'/capacity', [
        'authorized_weight_grams' => 8_000_000,
        'empty_weight_grams' => 6_000_000,
        'capacity_grams' => 120000,
    ])
        ->assertOk()
        ->assertJsonPath('data.capacity_grams', 120000);

    expect((int) ParcelSouteBudget::query()->where('departure_id', $departure->id)->value('capacity_grams'))
        ->toBe(120000);

    $this->get('/departures/'.$departure->uuid)
        ->assertInertia(fn (Assert $page) => $page
            ->where('parcelSoute.capacity_grams', 120000)
            ->where('parcelSoute.reserved_grams', 0)
            ->where('parcelSoute.remaining_grams', 120000));
});

it('keeps the soute read-only once the departure has left', function (): void {
    $fixture = apiParcelScenario();
    $departure = $fixture['departure'];
    $departure->update(['status' => DepartureStatus::Departed]);
    $this->actingAs($fixture['ops'], 'web');

    // La capacité se fige avec l'affectation : plus d'écriture après le départ.
    $this->get('/departures/'.$departure->uuid)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('parcelSoute.can_configure', false));

    expect(ParcelSouteBudget::query()->where('departure_id', $departure->id)->exists())->toBeFalse();
});
