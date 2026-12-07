<?php

use App\Modules\Parcels\Models\Parcel;
use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\PaymentManager;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    $settings = app(IntegrationsSettings::class);
    $settings->fedapayEnabled = true;
    $settings->fedapaySecretKey = 'test-fedapay-key';
    $settings->save();
});

/** @return array{0: Parcel, 1: array<string, mixed>} */
function weighedParcelForCatalogue($test): array
{
    $scenario = apiParcelScenario();
    Sanctum::actingAs($scenario['sender']);
    $uuid = $test->postJson('/api/v1/parcels', apiParcelPayload($scenario['corridor']))
        ->assertCreated()->json('data.uuid');
    $test->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/'.$uuid.'/inspect', ['weight_grams' => 5000, 'category' => 'allowed'])
        ->assertOk();

    return [Parcel::query()->where('uuid', $uuid)->firstOrFail(), $scenario];
}

it('only advertises the networks collected in the parcel country', function (): void {
    [$parcel] = weighedParcelForCatalogue($this);

    $methods = $this->getJson("/api/v1/parcels/{$parcel->uuid}/payment-methods")->assertOk()->json('data.methods');
    $fedapay = collect($methods)->firstWhere('code', 'mobile_money')['providers'][0];

    expect($fedapay['code'])->toBe('fedapay')
        ->and($fedapay['networks'])->toHaveCount(3)
        ->and($fedapay['networks'])->toContain(MobileMoneyNetwork::MtnMomo->value, MobileMoneyNetwork::MoovFlooz->value, MobileMoneyNetwork::CeltiisCash->value)
        ->and($fedapay['networks'])->not->toContain(MobileMoneyNetwork::WaveCi->value)
        ->and($fedapay['networks'])->not->toContain(MobileMoneyNetwork::OrangeMoneyCi->value)
        ->and($fedapay['networks'])->not->toContain(MobileMoneyNetwork::TmoneyTg->value);
});

it('labels every advertised network so two countries cannot render the same row', function (): void {
    [$parcel] = weighedParcelForCatalogue($this);

    $fedapay = collect($this->getJson("/api/v1/parcels/{$parcel->uuid}/payment-methods")->json('data.methods'))
        ->firstWhere('code', 'mobile_money')['providers'][0];

    expect($fedapay['network_options'][0])->toMatchArray([
        'code' => MobileMoneyNetwork::MtnMomo->value,
        'label' => MobileMoneyNetwork::MtnMomo->label(),
        'country' => 'BJ',
    ]);

    $labels = array_column($fedapay['network_options'], 'label');

    expect($labels)->toBe(array_values(array_unique($labels)));
});

it('rejects a network that belongs to another country with a stable 422', function (): void {
    [$parcel] = weighedParcelForCatalogue($this);

    $this->postJson("/api/v1/parcels/{$parcel->uuid}/payments", [
        'idempotency_key' => (string) Str::uuid(),
        'method' => 'mobile_money',
        'provider' => 'fedapay',
        'mobile_money_network' => MobileMoneyNetwork::WaveCi->value,
        'amount' => 1500,
    ])->assertStatus(422);
});

it('keeps the FedaPay catalogue aligned with the country requested by the caller', function (): void {
    $manager = app(PaymentManager::class);

    expect($manager->networksFor('fedapay'))->toHaveCount(3)
        ->and($manager->networksFor('fedapay', 'CI'))->toBe([
            MobileMoneyNetwork::MtnMomoCi->value,
            MobileMoneyNetwork::MoovFloozCi->value,
            MobileMoneyNetwork::WaveCi->value,
            MobileMoneyNetwork::OrangeMoneyCi->value,
        ])
        ->and($manager->networksFor('fedapay', 'TG'))->toBe([
            MobileMoneyNetwork::MoovFloozTg->value,
            MobileMoneyNetwork::TmoneyTg->value,
        ]);
});
