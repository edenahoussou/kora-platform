<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Models\TaxRule;
use App\Modules\IdentityAccess\Data\OtpPurpose;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use Database\Seeders\ParcelTariffV2Seeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

function activeParcelTariffForTest(): ParcelTariffVersion
{
    if (($version = ParcelTariffVersion::effective()) !== null) {
        return $version;
    }

    app(ParcelTariffV2Seeder::class)->run();
    $version = ParcelTariffVersion::query()->where('version_number', 2)->firstOrFail();
    $version->update([
        'status' => 'published',
        'effective_at' => now()->subMinute(),
        'published_at' => now(),
        'return_amount_fcfa' => 600,
    ]);

    return $version;
}

/**
 * Scénario partagé des tests d’API Colis : corridor Cotonou → Parakou, agent de
 * guichet, expéditeur passager, session de caisse et deux départs.
 *
 * @return array<string, mixed>
 */
function apiParcelScenario(): array
{
    activeParcelTariffForTest();
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create(['agency_id' => $originAgency->id, 'stop_id' => $originStop->id, 'enabled' => true]);
    $destination = ParcelHub::query()->create(['agency_id' => $destinationAgency->id, 'stop_id' => $destinationStop->id, 'enabled' => true]);
    $ops = User::factory()->create()->assignRole('operations_director');
    $agent = User::factory()->create(['agency_id' => $originAgency->id])->assignRole('agency_agent');
    $sender = User::factory()->create(['phone' => '+2290191000000'])->assignRole('passenger');
    TaxRule::query()->create([
        'service_type' => 'parcel', 'scope' => 'BJ', 'tax_code' => 'COLIS-BJ', 'tax_rate' => 18,
        'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
    ]);
    $departure = Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => Bus::query()->create(['registration_number' => 'API-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active'])->id,
        'conductor_id' => $ops->id,
        'departure_date' => now()->toDateString(),
        'departure_time' => '12:00',
        'status' => DepartureStatus::Boarding,
    ]);
    Departure::query()->create([
        'line_id' => $line->id,
        'bus_id' => Bus::query()->create(['registration_number' => 'INTAKE-'.Str::random(8), 'brand' => 'KORA', 'model' => 'Coach', 'seat_count' => 50, 'status' => 'active'])->id,
        'conductor_id' => $ops->id,
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [['stop_uuid' => $originStop->uuid], ['stop_uuid' => $destinationStop->uuid]],
    ]);
    $session = CashSession::factory()->create(['agent_id' => $agent->id, 'agency_id' => $originAgency->id]);
    $ledger = CashLedger::factory()->create(['cash_session_id' => $session->id]);

    return compact('origin', 'destination', 'agent', 'sender', 'ops', 'departure', 'ledger', 'originStop', 'destinationStop');
}

/** @return array<string, mixed> */
function apiParcelPayload(array $route, array $overrides = []): array
{
    return $overrides + [
        'deposit_hub_uuid' => $route['origin']->uuid, 'destination_hub_uuid' => $route['destination']->uuid,
        'idempotency_key' => (string) Str::uuid(),
        'sender_name' => 'Expéditeur privé',
        'sender_phone' => '+2290191000000',
        'recipient_name' => 'Destinataire privé',
        'recipient_phone' => '+2290191000001',
        'contents' => 'Livres',
        'weight_grams' => 5000,
    ];
}

/**
 * Crée un colis par l’API passager, le pèse au guichet puis l’encaisse en espèces.
 */
function apiCreatePaidParcel($test, array $route, User $agent, User $sender, array $overrides = []): Parcel
{
    Sanctum::actingAs($sender);
    $uuid = $test->postJson('/api/v1/parcels', apiParcelPayload($route, $overrides))
        ->assertCreated()->json('data.uuid');
    $test->actingAs($agent, 'web')->postJson('/parcels/data/'.$uuid.'/inspect', [
        'weight_grams' => 5000, 'category' => 'allowed',
    ])->assertOk();
    $test->postJson('/parcels/data/'.$uuid.'/pay', [
        'method' => 'cash',
        'amount' => 1500,
        'cash_received_amount' => 1500,
        'idempotency_key' => (string) Str::uuid(),
    ])->assertSuccessful();

    return Parcel::query()->where('uuid', $uuid)->firstOrFail();
}

/**
 * Crée un destinataire dont l’OTP a été vérifié puis consommé, condition de
 * l’accès « incoming » par hash de téléphone.
 */
function apiVerifiedRecipient(string $phone): User
{
    $recipient = User::factory()->create(['phone' => $phone])->assignRole('passenger');
    $challenge = pendingOtpChallenge($phone, OtpPurpose::LoginNewDevice, '123456', user: $recipient);
    $challenge->update(['verified_at' => now(), 'consumed_at' => now()]);

    return $recipient;
}
