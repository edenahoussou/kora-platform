<?php

use App\Modules\Parcels\Services\ParcelIntake;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    $scenario = apiParcelScenario();
    $this->ops = $scenario['ops'];
    $this->parcel = app(ParcelIntake::class)->createForDeposit(
        $scenario['origin'],
        $scenario['destination'],
        $scenario['agent'],
        apiParcelPayload($scenario),
        true,
    );
});

// PostgreSQL lève « invalid input syntax for type uuid » sur un segment malformé :
// la route doit le rejeter avant le binding, sinon la réponse est un 500.
it('rejects a malformed uuid segment on the OPS parcel routes', function (string $method, string $uri): void {
    $this->actingAs($this->ops, 'web')
        ->json($method, str_replace('{parcel}', $this->parcel->uuid, $uri))
        ->assertNotFound();
})->with([
    'parcel' => ['GET', '/parcels/data/not-a-uuid'],
    'parcel tracking' => ['GET', '/parcels/data/not-a-uuid/tracking'],
    'incident' => ['GET', '/parcels/data/{parcel}/incidents/not-a-uuid'],
    'refund' => ['POST', '/parcels/data/{parcel}/refunds/not-a-uuid/complete'],
    'hub' => ['POST', '/parcels/data/hubs/not-a-uuid/archive'],
    'departure manifest' => ['GET', '/parcels/data/departures/not-a-uuid/manifest'],
    'departure capacity' => ['PUT', '/parcels/data/departures/not-a-uuid/capacity'],
    'tariff version' => ['DELETE', '/parcels/data/tariff-policy/versions/not-a-uuid'],
]);

it('constrains every uuid-bound parameter of the OPS parcel routes', function (): void {
    $unconstrained = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'parcels/data'))
        ->flatMap(fn ($route) => collect($route->bindingFields())
            ->filter(fn ($field) => $field === 'uuid')
            ->keys()
            ->reject(fn (string $parameter) => array_key_exists($parameter, $route->wheres))
            ->map(fn (string $parameter) => "{$route->uri()} → {$parameter}"));

    expect($unconstrained)->toBeEmpty();
});
