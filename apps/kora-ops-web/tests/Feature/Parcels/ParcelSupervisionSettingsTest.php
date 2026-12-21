<?php

use App\Models\User;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

function lotGUser(string $role, ?Agency $agency = null): User
{
    return User::factory()->create(['agency_id' => $agency?->id])->assignRole($role);
}

/** @return array<string, int|bool> */
function lotGParcelSettingsPayload(array $overrides = []): array
{
    return array_merge([
        'parcelIntakeExpiryHours' => 48,
        'parcelMinimumWeightGrams' => 1,
        'parcelMaximumWeightGrams' => 30000,
        'parcelCashDeclarationThresholdFcfa' => 500000,
        'parcelFirstReminderDays' => 3,
        'parcelSecondReminderDays' => 7,
        'parcelReturnDays' => 30,
        'parcelHandoffMaxAttempts' => 5,
        'parcelFiscalAlertHours' => 20,
        'parcelRoutingHorizonDays' => 30,
        'parcelIdentityOverrideEnabled' => true,
    ], $overrides);
}

/**
 * @return array{origin: ParcelHub, destination: ParcelHub, originAgency: Agency, destinationAgency: Agency}
 */
function lotGNetwork(): array
{
    [$line, $originStop, $destinationStop] = lineWithStops();
    $originAgency = Agency::factory()->create(['country' => 'BJ']);
    $destinationAgency = Agency::factory()->create(['country' => 'BJ']);
    $origin = ParcelHub::query()->create([
        'agency_id' => $originAgency->id,
        'stop_id' => $originStop->id,
        'enabled' => true,
        'supports_weighing' => true,
    ]);
    $destination = ParcelHub::query()->create([
        'agency_id' => $destinationAgency->id,
        'stop_id' => $destinationStop->id,
        'enabled' => true,
        'supports_weighing' => true,
    ]);

    return compact('origin', 'destination', 'originAgency', 'destinationAgency', 'line');
}

function lotGParcel(array $network, ParcelStatus $status = ParcelStatus::Arrived, array $overrides = []): Parcel
{
    return Parcel::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'reference' => 'KC-G-'.strtoupper(Str::random(7)),
        'deposit_hub_id' => $network['origin']->id,
        'destination_hub_id' => $network['destination']->id,
        'custody_hub_id' => $status === ParcelStatus::Withdrawn ? null : $network['destination']->id,
        'status' => $status,
        'sender_name' => 'Lot G Sender',
        'sender_phone' => '+2290199000001',
        'recipient_name' => 'Lot G Recipient',
        'recipient_phone' => '+2290199000002',
        'recipient_phone_hash' => hash('sha256', 'lot-g-recipient'),
        'contents' => 'Documents Lot G',
        'declared_grams' => 2000,
        'weight_grams' => 2000,
        'expires_at' => now()->addDays(2),
        'available_at' => $status === ParcelStatus::Available ? now() : null,
        'return_due_at' => $status === ParcelStatus::Available ? now()->addDays(30) : null,
        'handoff_hash' => in_array($status, ['available', 'returned'], true) ? bcrypt('123456') : null,
    ], $overrides));
}

function lotGDeparture(array $network): Departure
{
    return Departure::query()->create([
        'line_id' => $network['line']->id,
        'bus_id' => Bus::query()->create([
            'registration_number' => 'LG-'.Str::random(8),
            'brand' => 'KORA',
            'model' => 'Coach',
            'seat_count' => 50,
            'status' => 'active',
        ])->id,
        'conductor_id' => User::factory()->create()->assignRole('conductor')->id,
        'departure_date' => now()->addDay()->toDateString(),
        'departure_time' => '08:00',
        'status' => DepartureStatus::Scheduled,
        'stop_times' => [
            ['stop_uuid' => $network['origin']->stop->uuid],
            ['stop_uuid' => $network['destination']->stop->uuid],
        ],
    ]);
}

it('exposes runtime parcel settings to network viewers and audits permitted changes', function (): void {
    $viewer = lotGUser('general_management');
    $ops = lotGUser('operations_director');

    $this->actingAs($viewer, 'web')
        ->getJson('/parcels/data/settings')
        ->assertOk()
        ->assertJsonPath('data.values.parcelFirstReminderDays', 3)
        ->assertJsonPath('data.values.parcelIdentityOverrideEnabled', true)
        ->assertJsonPath('data.values.parcelPassengerBaggageAllowanceGrams', 25_000)
        ->assertJsonPath('data.values.parcelPassengerBaggageExcessPerKgFcfa', 150)
        ->assertJsonPath('data.permissions.canManage', false);

    $this->actingAs($ops, 'web')
        ->putJson('/parcels/data/settings', lotGParcelSettingsPayload([
            'parcelFirstReminderDays' => 4,
            'parcelSecondReminderDays' => 8,
            'parcelReturnDays' => 30,
            'parcelHandoffMaxAttempts' => 4,
            'parcelIdentityOverrideEnabled' => false,
            'parcelPassengerBaggageAllowanceGrams' => 30_000,
            'parcelPassengerBaggageExcessPerKgFcfa' => 200,
        ]))
        ->assertOk()
        ->assertJsonPath('data.values.parcelFirstReminderDays', 4)
        ->assertJsonPath('data.values.parcelHandoffMaxAttempts', 4)
        ->assertJsonPath('data.values.parcelIdentityOverrideEnabled', false)
        ->assertJsonPath('data.values.parcelPassengerBaggageAllowanceGrams', 30_000)
        ->assertJsonPath('data.values.parcelPassengerBaggageExcessPerKgFcfa', 200)
        ->assertJsonPath('data.permissions.canManage', true);

    expect(app(OperationsSettings::class)->parcelHandoffMaxAttempts)->toBe(4)
        ->and(app(OperationsSettings::class)->parcelIdentityOverrideEnabled)->toBeFalse();

    $audit = DB::table('activity_log')->where('event', 'settings.updated')->latest('id')->first();
    expect($audit)->not->toBeNull();
    $properties = json_decode((string) $audit->properties, true, flags: JSON_THROW_ON_ERROR);
    expect($properties['group'])->toBe('operations')
        ->and($properties['fields'])->toContain('parcelHandoffMaxAttempts')
        ->and($properties['fields'])->toContain('parcelIdentityOverrideEnabled')
        ->and($properties['fields'])->toContain('parcelPassengerBaggageAllowanceGrams', 'parcelPassengerBaggageExcessPerKgFcfa')
        ->and($properties['before']['parcelHandoffMaxAttempts'])->toBe(5)
        ->and($properties['after']['parcelHandoffMaxAttempts'])->toBe(4);
});

it('rejects incoherent reminder windows and settings mutations without permission', function (): void {
    $ops = lotGUser('operations_director');
    $viewer = lotGUser('general_management');

    $this->actingAs($ops, 'web')
        ->putJson('/parcels/data/settings', lotGParcelSettingsPayload([
            'parcelFirstReminderDays' => 8,
            'parcelSecondReminderDays' => 4,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('parcelSecondReminderDays');

    $this->actingAs($viewer, 'web')
        ->putJson('/parcels/data/settings', lotGParcelSettingsPayload())
        ->assertForbidden();

    expect(app(OperationsSettings::class)->parcelFirstReminderDays)->toBe(3);
});

it('applies the runtime identity policy to handoff capabilities and release', function (): void {
    $network = lotGNetwork();
    $parcel = lotGParcel($network, ParcelStatus::Available);
    $admin = lotGUser('system_admin');

    $this->actingAs($admin, 'web')
        ->getJson("/parcels/data/{$parcel->uuid}")
        ->assertOk()
        ->assertJsonPath('data.can_override_handoff', true);

    app(OperationsSettings::class)->fill(['parcelIdentityOverrideEnabled' => false])->save();

    $this->actingAs($admin, 'web')
        ->getJson("/parcels/data/{$parcel->uuid}")
        ->assertOk()
        ->assertJsonPath('data.can_override_handoff', false);

    $this->actingAs($admin, 'web')
        ->postJson("/parcels/data/{$parcel->uuid}/release", [
            'identity_type' => 'national_id',
            'reason' => 'Destinataire sans téléphone',
        ])
        ->assertStatus(409);

    expect($parcel->refresh()->status)->toBe(ParcelStatus::Available);
});

it('does not serve the retired administrative overview or its export', function (): void {
    $ops = lotGUser('operations_director');

    $this->actingAs($ops, 'web')->getJson('/parcels/data/supervision')->assertNotFound();
    $this->getJson('/parcels/data/supervision/export')->assertNotFound();
    $this->getJson('/parcels/data/not-a-uuid/tracking')->assertNotFound();
});
