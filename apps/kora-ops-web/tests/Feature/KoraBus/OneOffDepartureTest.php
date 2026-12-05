<?php

use App\Models\User;
use App\Modules\Booking\Services\ItinerarySearchService;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\Departures\Actions\ResolveDepartureSellabilityAction;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OneOffDeparture;
use App\Modules\Departures\Services\DepartureSearchService;
use App\Modules\DynamicPricing\Actions\CalculateQuoteAction;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\Settings\Settings\OperationsSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 07:30:00', 'Africa/Porto-Novo'));
    $this->seed(KoraBusRolePermissionSeeder::class);
    $this->actor = User::factory()->create()->assignRole('operations_director');
    $this->origin = oneOffPoint('Cotonou', 'BJ');
    $this->mid = oneOffPoint('Lomé', 'TG');
    $this->destination = oneOffPoint('Accra', 'GH');
    $this->bus = oneOffBus('K-17');
    $this->payload = [
        'id' => (string) Str::uuid(), 'revision' => 0, 'state' => 'draft',
        'stop_uuids' => [$this->origin->uuid, $this->destination->uuid],
        'date' => '2026-12-07', 'time' => '09:00', 'timezone' => 'Africa/Porto-Novo',
    ];
    $settings = app(OperationsSettings::class);
    $settings->saleCutoffMinutes = 15;
    $settings->save();
});

function oneOffPoint(string $city, string $country): PhysicalStop
{
    return PhysicalStop::query()->create(['uuid' => (string) Str::uuid(), 'name' => 'Arrêt '.$city, 'city' => $city, 'country' => $country, 'status' => 'active']);
}

function oneOffBus(string $registration): Bus
{
    $bus = Bus::query()->create(['registration_number' => $registration, 'brand' => 'KORA', 'model' => 'Bus', 'seat_count' => 1, 'status' => 'active']);
    Seat::query()->create(['bus_id' => $bus->id, 'code' => '1A', 'type' => 'standard', 'sellable' => true, 'status' => 'active']);

    return $bus;
}

it('saves and resumes a draft without a bus and publishes at most once', function (): void {
    $route = route('programming.one-off.save');
    $this->actingAs($this->actor)->postJson($route, $this->payload)
        ->assertOk()->assertJsonPath('state', 'draft')->assertJsonPath('revision', 1)
        ->assertJsonPath('departureUuid', null);
    expect(Departure::query()->count())->toBe(0);

    $this->withoutVite();
    $this->get(route('programming.index', ['date' => '2026-12-07', 'view' => 'list']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('oneOffDepartures.0.id', $this->payload['id'])
            ->where('oneOffDepartures.0.state', 'draft')->where('oneOffDepartures.0.stop_uuids.0', $this->origin->uuid));

    $publish = array_replace($this->payload, ['revision' => 1, 'state' => 'published', 'duration' => 240, 'bus_uuid' => $this->bus->uuid]);
    $uuid = $this->postJson($route, $publish)->assertOk()->assertJsonPath('revision', 2)->json('departureUuid');
    $this->postJson($route, $publish)->assertOk()->assertJsonPath('departureUuid', $uuid)->assertJsonPath('revision', 2);
    $this->postJson($route, array_replace($publish, ['time' => '10:00']))->assertConflict();

    $departure = Departure::query()->where('uuid', $uuid)->firstOrFail();
    expect(OneOffDeparture::query()->count())->toBe(1)
        ->and($departure->tripStops()->pluck('physical_stop_id')->all())->toBe([$this->origin->id, $this->destination->id])
        ->and($departure->scheduledDepartureAt()->utc()->format('H:i'))->toBe('08:00')
        ->and(Line::query()->commercial()->count())->toBe(0)
        ->and(app(ResolveDepartureSellabilityAction::class)->handle($departure)->isSellable)->toBeFalse();
});

it('applies prices only to the published departure and supports adding a missing segment price', function (): void {
    $route = route('programming.one-off.save');
    $points = [$this->origin->uuid, $this->mid->uuid, $this->destination->uuid];
    $pricedSegment = ['origin' => $points[0], 'destination' => $points[2], 'amount' => 4750];
    $publish = array_replace($this->payload, [
        'state' => 'published', 'stop_uuids' => $points, 'duration' => 240,
        'bus_uuid' => $this->bus->uuid, 'prices' => [$pricedSegment],
    ]);

    $uuid = $this->actingAs($this->actor)->postJson($route, $publish)->assertOk()->json('departureUuid');
    $departure = Departure::query()->where('uuid', $uuid)->firstOrFail();
    [$origin, $mid, $destination] = $departure->tripStops()->all();
    $pricing = app(CalculateQuoteAction::class);
    expect($pricing->handle($departure, $origin, $destination)->final_amount)->toEqual(4750)
        ->and(Fare::query()->count())->toBe(0);
    expect(fn () => $pricing->handle($departure, $mid, $destination))->toThrow(ValidationException::class);

    $otherUuid = $this->postJson($route, array_replace($publish, [
        'id' => (string) Str::uuid(), 'bus_uuid' => oneOffBus('K-21')->uuid, 'prices' => [],
    ]))->assertOk()->json('departureUuid');
    $other = Departure::query()->where('uuid', $otherUuid)->firstOrFail();
    expect($departure->line_id)->toBe($other->line_id)
        ->and(app(ResolveDepartureSellabilityAction::class)->handle($other)->isSellable)->toBeFalse();

    $add = ['origin' => $points[1], 'destination' => $points[2], 'amount' => 2100];
    $this->postJson($route, array_replace($publish, ['revision' => 1, 'prices' => [$pricedSegment, $add]]))
        ->assertOk()->assertJsonPath('departureUuid', $uuid);
    expect($pricing->handle($departure, $mid, $destination)->final_amount)->toEqual(2100);
    $itineraries = app(ItinerarySearchService::class)->search($this->mid->uuid, $this->destination->uuid, CarbonImmutable::parse('2026-12-07'));
    expect($itineraries)->toHaveCount(1);
    $sellable = app(DepartureSearchService::class)->searchSellable([
        'from' => 'Lomé', 'to' => 'Accra', 'date' => '2026-12-07',
    ], sellableOnly: true);
    expect($sellable)->toHaveCount(1)->and($sellable->first()->departure->uuid)->toBe($uuid);
});

it('rechecks resource conflicts and rejects an omitted or reversed fare segment', function (): void {
    $route = route('programming.one-off.save');
    $publish = array_replace($this->payload, ['state' => 'published', 'duration' => 240, 'bus_uuid' => $this->bus->uuid]);
    $this->actingAs($this->actor)->postJson($route, $publish)->assertOk();
    $second = array_replace($publish, ['id' => (string) Str::uuid()]);
    $preview = $this->postJson(route('programming.one-off.preview'), $second)->assertOk();
    $preview->assertJsonPath('duplicateBus', 'K-17')->assertJsonPath('buses.0.seats', 1);
    expect($preview->json('buses.0.conflict'))->toContain('Déjà affecté');
    $this->postJson($route, $second)->assertUnprocessable()->assertJsonValidationErrors('bus_uuid');
    $this->postJson($route, array_replace($second, [
        'prices' => [['origin' => $this->origin->uuid, 'destination' => $this->mid->uuid, 'amount' => 2500]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('prices');
    expect(OneOffDeparture::query()->count())->toBe(1);
});

it('accepts publication after the sale cutoff and denies publication after departure', function (): void {
    $route = route('programming.one-off.save');
    $publish = array_replace($this->payload, [
        'state' => 'published', 'time' => '07:40', 'duration' => 240, 'bus_uuid' => $this->bus->uuid,
        'prices' => [['origin' => $this->origin->uuid, 'destination' => $this->destination->uuid, 'amount' => 2000]],
    ]);
    $uuid = $this->actingAs($this->actor)->postJson($route, $publish)->assertOk()->json('departureUuid');
    expect(app(ResolveDepartureSellabilityAction::class)->handle(Departure::query()->where('uuid', $uuid)->firstOrFail())->reason->value)->toBe('past_cutoff');
    $this->postJson($route, array_replace($publish, ['id' => (string) Str::uuid(), 'time' => '07:29']))
        ->assertUnprocessable()->assertJsonValidationErrors('time');
    $this->actingAs(User::factory()->create())->postJson($route, $publish)->assertForbidden();
});
