<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Data\ParcelTariffVersionStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelCharge;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Parcels\Services\ParcelPricing;
use App\Modules\Parcels\Services\ParcelTariffVersionManager;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

/** @return array<string, mixed> */
function pricingFixture(bool $partner = false): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $point = null;

    if ($partner) {
        $originAgency = Agency::factory()->create(['kind' => 'partner', 'country' => 'BJ']);
        $point = KoraPoint::factory()->create(['agency_id' => $originAgency->id]);
        $origin = ParcelHub::query()->create([
            'agency_id' => $originAgency->id,
            'kora_point_id' => $point->id,
            'kind' => ParcelHub::KIND_PARTNER_POINT,
            'stop_id' => $originStop->id,
            'enabled' => true,
            'supports_weighing' => true,
        ]);
    } else {
        $originAgency = Agency::factory()->create(['country' => 'BJ']);
        $origin = ParcelHub::query()->create([
            'agency_id' => $originAgency->id,
            'stop_id' => $originStop->id,
            'enabled' => true,
            'supports_weighing' => true,
        ]);
    }

    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $destination = ParcelHub::query()->create([
        'agency_id' => $destinationAgency->id,
        'stop_id' => $destinationStop->id,
        'enabled' => true,
    ]);
    $version = activeParcelTariffForTest();
    $bus = Bus::query()->create(['registration_number' => 'PRICE-'.Str::random(8), 'brand' => 'Kora', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active']);
    Departure::query()->create([
        'line_id' => $line->id, 'bus_id' => $bus->id,
        'departure_date' => now()->addDay()->toDateString(), 'departure_time' => '08:00', 'status' => 'scheduled',
    ]);
    $taxRule = TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);
    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');

    return compact(
        'line', 'originStop', 'destinationStop', 'originAgency', 'destinationAgency',
        'origin', 'destination', 'version', 'taxRule', 'agent', 'point',
    );
}

test('the CDC weight boundaries produce the expected amounts', function (int $grams, int $expected): void {
    $fixture = pricingFixture();

    $quote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], $grams);

    expect($quote['total'])->toBe($expected)
        ->and($quote['currency'])->toBe('XOF')
        ->and($quote['tariff_version'])->toBe(2)
        ->and($quote['pricing_snapshot']['components']['transport'])->toBe($expected);
})->with([
    'base at 5 kg' => [5000, 1500],
    'first extra gram' => [5001, 3000],
    'two 5 kg blocks' => [10000, 3000],
    'maximum 30 kg' => [30000, 6000],
]);

test('a weight above the configured maximum is refused', function (): void {
    $fixture = pricingFixture();

    expect(fn () => app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 30001))
        ->toThrow(ValidationException::class);
});

test('the grid gives the same price at a partner point and an agency', function (): void {
    $fixture = pricingFixture(partner: true);
    $quote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 5000);
    expect($quote['tariff_version'])->toBe(2)->and($quote['total'])->toBe(1500);
});

test('a scheduled version cannot replace the grid in force yet', function (): void {
    $fixture = pricingFixture();
    ParcelTariffVersion::query()->create([
        'version_number' => 3, 'status' => ParcelTariffVersionStatus::Published, 'effective_at' => now()->addDay(),
        'high_value_threshold_fcfa' => 300000,
    ]);
    expect(app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 5000)['tariff_version'])->toBe(2);
});

test('a disabled deposit location refuses quoting', function (): void {
    $fixture = pricingFixture();
    $fixture['origin']->update(['enabled' => false]);
    $this->postJson('/api/v1/parcels/quote', [
        'deposit_hub_uuid' => $fixture['origin']->uuid, 'destination_hub_uuid' => $fixture['destination']->uuid,
        'weight_grams' => 5000,
    ])->assertConflict();
});

test('OPS and API expose the same public quote detail', function (): void {
    $fixture = pricingFixture();

    $api = $this->postJson('/api/v1/parcels/quote', [
        'deposit_hub_uuid' => $fixture['origin']->uuid,
        'destination_hub_uuid' => $fixture['destination']->uuid,
        'weight_grams' => 5001,
        'declared_value' => 150000,
    ])->assertOk()->json('data');

    $ops = $this->actingAs($fixture['agent'], 'web')
        ->postJson('/parcels/data/quote', [
            'deposit_hub_uuid' => $fixture['origin']->uuid,
            'destination_hub_uuid' => $fixture['destination']->uuid,
            'weight_grams' => 5001,
            'declared_value' => 150000,
            'is_out_of_gauge' => false,
            'out_of_gauge_items' => null,
        ])->assertOk()->json('data');

    expect($ops)->toBe($api)
        ->and($api['total'])->toBe(6000)
        ->and($api['net'])->toBe(5085)
        ->and($api['tax'])->toBe(915)
        ->and($api['components']['transport'])->toBe(3000)
        ->and($api['components']['value_surcharge'])->toBe(3000)
        ->and($api['rates']['value_reference_basis_points'])->toBe(200)
        ->and($api['rates']['value_applied_basis_points'])->toBe(200)
        ->and($api['estimated'])->toBeTrue();
});

test('publishing a tariff creates a new version and leaves historical charges untouched', function (): void {
    $fixture = pricingFixture();
    $parcel = Parcel::query()->create([
        'reference' => 'KC-20261120-'.Str::padLeft((string) random_int(0, 99999), 5, '0'),
        'destination_hub_id' => $fixture['destination']->id,
        'deposit_hub_id' => $fixture['origin']->id,
        'selling_agency_id' => $fixture['originAgency']->id,
        'idempotency_key' => (string) Str::uuid(),
        'status' => ParcelStatus::Weighed,
        'sender_name' => 'Pricing Sender',
        'sender_phone' => '+2290191000000',
        'recipient_name' => 'Pricing Recipient',
        'recipient_phone' => '+2290191000001',
        'recipient_phone_hash' => hash('sha256', '+2290191000001'),
        'contents' => 'Books',
        'declared_grams' => 5000,
        'weight_grams' => 5000,
        'expires_at' => now()->addDays(30),
    ]);
    $oldQuote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 5000);
    $charge = ParcelCharge::query()->create([
        'parcel_id' => $parcel->id,
        'tariff_version_id' => $oldQuote['tariff_version_id'],
        'pricing_snapshot' => $oldQuote['pricing_snapshot'],
        'tax_rule_id' => $oldQuote['tax_rule_id'],
        'total' => $oldQuote['total'],
        'net' => $oldQuote['net'],
        'tax' => $oldQuote['tax'],
        'tax_code' => $oldQuote['tax_code'],
        'tax_rate' => $oldQuote['tax_rate'],
        'fiscal_group' => $oldQuote['fiscal_group'],
    ]);

    $director = User::factory()->create()->assignRole('operations_director');
    $draft = app(ParcelTariffVersionManager::class)->createDraft($fixture['version']->uuid, $director);
    $draft->rules()->where('kind', 'weight_tier')->where('from_grams', 1)->update(['amount_fcfa' => 2000]);
    $draft->rules()->where('kind', 'value_surcharge')->whereNull('minimum_basis_points')->update(['minimum_basis_points' => 0]);
    $draft->rules()->where('kind', 'value_surcharge')->whereNull('maximum_basis_points')->update(['maximum_basis_points' => 10000]);
    app(ParcelTariffVersionManager::class)->publish($draft->uuid, null, $director);

    $newQuote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 5000);

    expect($charge->fresh()->total)->toBe(1500)
        ->and($newQuote['tariff_version'])->toBe(3)
        ->and($newQuote['total'])->toBe(2000);
});

test('a role without the tariff permission cannot publish a grid', function (): void {
    $fixture = pricingFixture();

    $this->actingAs($fixture['agent'], 'web')
        ->postJson('/parcels/data/tariff-policy/publish', ['version_uuid' => $fixture['version']->uuid])->assertForbidden();
});
test('the configuration payload exposes the runtime currency and grid versions', function (): void {
    $fixture = pricingFixture();
    $director = User::factory()->create()->assignRole('operations_director');

    $this->actingAs($director, 'web')
        ->getJson('/parcels/data/configuration')
        ->assertOk()
        ->assertJsonPath('data.currency', 'XOF')
        ->assertJsonPath('data.routes.0.origin_hub_uuid', $fixture['origin']->uuid)
        ->assertJsonMissingPath('data.corridors');
});

test('a role without the intake permission cannot request an OPS quote', function (): void {
    $fixture = pricingFixture();
    $viewer = User::factory()->create()->assignRole('general_management');

    $this->actingAs($viewer, 'web')
        ->postJson('/parcels/data/quote', [
            'deposit_hub_uuid' => $fixture['origin']->uuid,
            'destination_hub_uuid' => $fixture['destination']->uuid,
            'weight_grams' => 5000,
        ])->assertForbidden();
});

test('a return only uses the forfait published on the effective grid', function (): void {
    $fixture = pricingFixture();
    $pricing = app(ParcelPricing::class);
    $quote = $pricing->calculate($fixture['origin'], $fixture['destination'], 5000, return: true);
    expect($quote['total'])->toBe(600)
        ->and($quote['net'])->toBe(508)
        ->and($quote['tax'])->toBe(92);

    $fixture['version']->update(['return_amount_fcfa' => null]);
    expect(fn () => $pricing->calculate($fixture['origin'], $fixture['destination'], 5000, return: true))
        ->toThrow(HttpException::class, 'Renseignez un forfait retour');
});

test('the international quote shows the customs provision but does not create a charge with unvalidated taxation', function (): void {
    $fixture = pricingFixture();
    $fixture['destinationStop']->update(['country' => 'CI']);
    $fixture['destination']->unsetRelation('stop');
    $pricing = app(ParcelPricing::class);
    $input = ['declared_value' => 200000, 'goods_category' => 'electronics_valuables'];
    $quote = $pricing->present($pricing->calculate($fixture['origin'], $fixture['destination'], 10000, $input));

    expect($quote['total'])->toBe(109900)
        ->and($quote['components']['customs_provision'])->toBe(100000)
        ->and($quote['net'])->toBeNull()
        ->and($quote['tax'])->toBeNull();
    expect(fn () => $pricing->calculate($fixture['origin'], $fixture['destination'], 10000, $input, actor: $fixture['agent']))
        ->toThrow(HttpException::class, 'La ventilation fiscale');
});

test('a high-value shipment requires a recorded agency manager decision on the actual charge', function (): void {
    $fixture = pricingFixture();
    $manager = User::factory()->create(['agency_id' => $fixture['originAgency']->id])->assignRole('agency_manager');
    $pricing = app(ParcelPricing::class);
    $input = ['declared_value' => 350000, 'approve_tariff' => true];

    expect(fn () => $pricing->calculate($fixture['origin'], $fixture['destination'], 5000, $input, actor: $fixture['agent']))
        ->toThrow(HttpException::class, 'Le responsable de l’agence');
    $quote = $pricing->calculate($fixture['origin'], $fixture['destination'], 5000, $input, actor: $manager);

    expect($quote['pricing_snapshot']['approval']['actor_id'])->toBe($manager->id)
        ->and($quote['tariff_version_id'])->toBe($fixture['version']->id);
});

test('the out-of-gauge catalogue prices a documented zone A mixed lot', function (): void {
    $fixture = pricingFixture();
    $fixture['destinationStop']->update(['country' => 'TG']);

    $quote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 25000, [
        'is_out_of_gauge' => true,
        'declared_value' => 100000,
        'goods_category' => 'personal_goods',
        'out_of_gauge_items' => [
            ['code' => 'VELO', 'quantity' => 1],
            ['code' => 'SIEGE', 'quantity' => 2],
        ],
    ]);

    expect($quote['total'])->toBe(38000)
        ->and($quote['pricing_snapshot']['pricing_mode'])->toBe('out_of_gauge')
        ->and($quote['pricing_snapshot']['components'])->toMatchArray([
            'transport' => 11000,
            'value_surcharge' => 2000,
            'customs_provision' => 25000,
        ])
        ->and($quote['pricing_snapshot']['out_of_gauge_items'])->toHaveCount(2);
});

test('a motorcycle requires its registration number and fuel confirmation', function (): void {
    $fixture = pricingFixture();
    $fixture['destinationStop']->update(['country' => 'TG']);

    expect(fn () => app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 90000, [
        'is_out_of_gauge' => true,
        'declared_value' => 100000,
        'goods_category' => 'personal_goods',
        'out_of_gauge_items' => [
            ['code' => 'MOTO-P', 'quantity' => 1],
        ],
    ]))->toThrow(ValidationException::class);

    $quote = app(ParcelPricing::class)->calculate($fixture['origin'], $fixture['destination'], 90000, [
        'is_out_of_gauge' => true,
        'declared_value' => 100000,
        'goods_category' => 'personal_goods',
        'out_of_gauge_items' => [
            ['code' => 'MOTO-P', 'quantity' => 1, 'registration_number' => 'RB-1234-AA', 'fuel_drained' => true],
        ],
    ]);

    expect($quote['pricing_snapshot']['components']['transport'])->toBe(10000)
        ->and($quote['pricing_snapshot']['out_of_gauge_items'][0]['registration_number'])->toBe('RB-1234-AA');
});
