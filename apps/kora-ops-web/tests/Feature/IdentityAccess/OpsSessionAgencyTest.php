<?php

use App\Models\User;
use App\Modules\IdentityAccess\Data\TerminalP501Status;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\IdentityAccess\Models\TerminalSession;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Testing\TestResponse;

/**
 * MEZ-197 (retour lead) : une agence doit pouvoir ouvrir une session OPS
 * Mobile sur le terminal de son guichet, sans que ce terminal soit
 * nominativement affecté à chaque agent. L'affectation personnelle reste
 * prioritaire et l'isolation entre agences est vérifiée.
 */
beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);

    // Ces tests portent sur l'ouverture de session elle-même.
    $this->autoOpenOpsSession = false;
});

function agencySessionUser(string $role, ?int $agencyId): User
{
    $user = User::factory()->create(['agency_id' => $agencyId]);
    $user->assignRole($role);

    return $user;
}

function agencySessionAgency(string $code): Agency
{
    return Agency::query()->create([
        'code' => $code,
        'name' => 'Agence '.$code,
        'city' => 'Cotonou',
        'status' => 'active',
    ]);
}

function agencySessionTerminal(
    string $serial,
    ?int $agencyId = null,
    ?int $assignedUserId = null,
): TerminalP501 {
    return TerminalP501::query()->create([
        'serial_number' => $serial,
        'status' => TerminalP501Status::Active->value,
        'agency_id' => $agencyId,
        'assigned_user_id' => $assignedUserId,
    ]);
}

function agencySessionHandshake(User $user, string $serial): TestResponse
{
    return test()
        ->withToken($user->createToken('device:field', ['*'], now()->addDays(7))->plainTextToken)
        ->withHeader('X-Terminal-Serial', $serial)
        ->postJson('/api/v1/ops-mobile/terminal/handshake', ['serial_number' => $serial]);
}

it('opens a session for an agency agent on the terminal shared by their agency', function (): void {
    $agency = agencySessionAgency('AG-COT-77');
    $agent = agencySessionUser('agency_agent', $agency->id);
    agencySessionTerminal('P501-AG-001', $agency->id);

    $response = agencySessionHandshake($agent, 'P501-AG-001')->assertOk();

    expect($response->json('data.session.state'))->toBe('active')
        ->and($response->json('data.agency.code'))->toBe('AG-COT-77')
        ->and($response->json('data.user.requires_terminal'))->toBeTrue();

    $this->assertDatabaseHas('terminal_sessions', [
        'user_id' => $agent->id,
        'revoked_at' => null,
    ]);
});

it('keeps that session usable on the crew routes', function (): void {
    $agency = agencySessionAgency('AG-COT-78');
    $agent = agencySessionUser('agency_agent', $agency->id);
    agencySessionTerminal('P501-AG-002', $agency->id);

    $token = $agent->createToken('device:field', ['*'], now()->addDays(7))->plainTextToken;

    test()->withToken($token)->withHeader('X-Terminal-Serial', 'P501-AG-002')
        ->postJson('/api/v1/ops-mobile/terminal/handshake', ['serial_number' => 'P501-AG-002'])
        ->assertOk();

    test()->withToken($token)->withHeader('X-Terminal-Serial', 'P501-AG-002')
        ->getJson('/api/v1/ops/departures')
        ->assertOk();
});

it('refuses a terminal shared by another agency', function (): void {
    $own = agencySessionAgency('AG-COT-79');
    $other = agencySessionAgency('AG-PAR-80');
    $agent = agencySessionUser('agency_agent', $own->id);
    agencySessionTerminal('P501-AG-003', $other->id);

    $response = agencySessionHandshake($agent, 'P501-AG-003')->assertForbidden();

    expect($response->json('error.code'))->toBe('terminal_not_assigned')
        ->and(TerminalSession::query()->count())->toBe(0);
});

it('still refuses a terminal personally assigned to someone else without agency scope', function (): void {
    $conductor = agencySessionUser('conductor', null);
    $agent = agencySessionUser('agency_agent', null);
    agencySessionTerminal('P501-AG-004', null, $conductor->id);

    agencySessionHandshake($agent, 'P501-AG-004')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'terminal_not_assigned');
});

it('keeps the personal conductor assignment working', function (): void {
    $conductor = agencySessionUser('conductor', null);
    agencySessionTerminal('P501-AG-005', null, $conductor->id);

    agencySessionHandshake($conductor, 'P501-AG-005')->assertOk();
});
