<?php

use App\Models\User;
use App\Modules\Parcels\Jobs\FiscalizeParcelInvoiceJob;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelIncident;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Queue::fake([FiscalizeParcelInvoiceJob::class]);
});

it('exposes only the public tracking contract and keeps PII out of reference and shared links', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    $tracking = $this->getJson('/api/v1/parcels/tracking/'.$parcel->reference)->assertOk();
    $public = $tracking->json('data');

    expect(array_keys($public))->toBe([
        'reference', 'status', 'origin', 'destination', 'weight_grams',
        'withdraw_by', 'eta', 'last_event_at', 'timeline',
    ])->and($public)->not->toHaveKey('sender_name')
        ->not->toHaveKey('recipient_name')
        ->not->toHaveKey('sender_phone')
        ->not->toHaveKey('recipient_phone')
        ->not->toHaveKey('contents')
        ->not->toHaveKey('handoff_code')
        ->not->toHaveKey('share_hash');

    $tracking->assertJsonMissingPath('data.sender_name')
        ->assertJsonMissingPath('data.recipient_phone')
        ->assertJsonMissingPath('data.contents')
        ->assertJsonMissingPath('data.handoff_code');
    expect($tracking->getContent())->not->toContain('Expéditeur privé')
        ->not->toContain('Destinataire privé')
        ->not->toContain('+2290191000001');

    Sanctum::actingAs($sender);
    $share = $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/share')->assertOk();
    $path = $share->json('data.path');
    $token = basename((string) $path);
    expect($path)->toStartWith('/api/v1/parcels/shared/')->and(strlen($token))->toBe(48);

    $shared = $this->getJson($path)->assertOk();
    expect($shared->json('data'))->toBe($public);
    $this->deleteJson('/api/v1/parcels/'.$parcel->uuid.'/share')->assertNoContent();
    $this->getJson($path)->assertNotFound();

    $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/share')->assertOk();
    $revoked = $this->getJson($path)->assertNotFound();
    expect($revoked->getContent())->not->toContain('Destinataire privé');
});

it('returns a neutral 404 on unknown public tracking routes', function (): void {
    $unknownReference = $this->getJson('/api/v1/parcels/tracking/KC-20260101-99999')->assertNotFound();
    $unknownToken = $this->getJson('/api/v1/parcels/shared/'.str_repeat('a', 48))->assertNotFound();

    foreach ([$unknownReference, $unknownToken] as $response) {
        expect($response->json('message'))->toBe('Ressource introuvable.')
            ->and($response->getContent())->not->toContain('App\\\\Modules\\\\Parcels')
            ->and($response->getContent())->not->toContain('No query results');
    }
});

it('keeps holder creation idempotent and exposes only UUIDs and public references', function (): void {
    $route = apiParcelScenario();
    extract($route);
    Sanctum::actingAs($sender);
    $payload = apiParcelPayload($route, ['idempotency_key' => '11111111-1111-4111-8111-111111111111']);

    $first = $this->postJson('/api/v1/parcels', $payload)->assertCreated();
    $second = $this->postJson('/api/v1/parcels', $payload)->assertOk();

    expect($first->json('data.uuid'))->toBe($second->json('data.uuid'))
        ->and(Parcel::query()->count())->toBe(1)
        ->and($first->json('data'))->not->toHaveKey('id')
        ->and($second->json('data'))->not->toHaveKey('id');
});

it('does not serve the OPS handoff proof through the holder documents endpoint', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    Sanctum::actingAs($sender);
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=handoff_proof')->assertNotFound();
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=receipt')
        ->assertOk()->assertJsonPath('data.kind', 'receipt')->assertJsonPath('data.fiscal_status', 'pending');
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=label')
        ->assertOk()->assertJsonPath('data.kind', 'label')
        ->assertJsonMissingPath('data.sender_name')
        ->assertJsonMissingPath('data.recipient_name');

    $recipient = apiVerifiedRecipient('+2290191000001');
    Sanctum::actingAs($recipient);
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=label')
        ->assertOk()->assertJsonPath('data.kind', 'label')
        ->assertJsonMissingPath('data.recipient_name');
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=receipt')->assertNotFound();
    $this->getJson('/api/v1/parcels/'.$parcel->uuid.'/documents?kind=handoff_proof')->assertNotFound();
});

it('authorizes incident reporting only for the holder or a verified recipient', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    $stranger = User::factory()->create()->assignRole('passenger');

    Sanctum::actingAs($stranger);
    $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/incidents', [
        'kind' => 'damage', 'description' => 'Carton enfoncé',
    ])->assertNotFound();

    Sanctum::actingAs($sender);
    $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/incidents', [
        'kind' => 'damage', 'description' => 'Carton enfoncé',
    ])->assertCreated()->assertJsonStructure(['data' => ['uuid']]);

    $recipient = apiVerifiedRecipient('+2290191000001');
    Sanctum::actingAs($recipient);
    $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/incidents', [
        'kind' => 'loss', 'description' => 'Contenu incomplet',
    ])->assertCreated()->assertJsonStructure(['data' => ['uuid']]);

    expect(ParcelIncident::query()->where('parcel_id', $parcel->id)->count())->toBe(2)
        ->and(ParcelIncident::query()->where('parcel_id', $parcel->id)->where('blocking', true)->count())->toBe(0);

    $tracking = $this->getJson('/api/v1/parcels/tracking/'.$parcel->reference)->assertOk();
    expect($tracking->getContent())->not->toContain('incident_reported')
        ->not->toContain('Carton enfoncé');
});

it('denies holder endpoints without authentication and hides a foreign parcel', function (): void {
    $route = apiParcelScenario();
    extract($route);
    Sanctum::actingAs($sender);
    $uuid = $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');

    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/parcels')->assertUnauthorized();
    $this->getJson('/api/v1/parcels/'.$uuid)->assertUnauthorized();

    $stranger = User::factory()->create()->assignRole('passenger');
    Sanctum::actingAs($stranger);
    $this->getJson('/api/v1/parcels/'.$uuid)->assertNotFound();
    $this->getJson('/api/v1/parcels/'.$uuid.'/documents?kind=label')->assertNotFound();
});

it('returns explicit business messages for client payment, cancellation and unreferenced incidents', function (): void {
    $route = apiParcelScenario();
    extract($route);
    Sanctum::actingAs($sender);

    $cancelled = $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');
    $this->postJson('/api/v1/parcels/'.$cancelled.'/cancel')->assertOk();
    $this->postJson('/api/v1/parcels/'.$cancelled.'/cancel')
        ->assertStatus(409)
        ->assertJsonPath('message', 'Le colis ne peut pas être annulé dans son statut actuel.');

    $cash = $this->postJson('/api/v1/parcels', apiParcelPayload($route))->assertCreated()->json('data.uuid');
    $this->postJson('/api/v1/parcels/'.$cash.'/payments', [
        'idempotency_key' => (string) Str::uuid(),
        'method' => 'cash',
        'amount' => 1500,
    ])->assertStatus(422)
        ->assertJsonPath('message', 'Le moyen de paiement cash n’est pas disponible depuis l’application.')
        ->assertJsonPath('errors.method.0', 'Le moyen de paiement cash n’est pas disponible depuis l’application.');

    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);
    $parcel->update(['reference' => null]);
    Sanctum::actingAs($sender);
    $this->postJson('/api/v1/parcels/'.$parcel->uuid.'/incidents', [
        'kind' => 'damage', 'description' => 'Carton enfoncé',
    ])->assertStatus(409)
        ->assertJsonPath('message', 'Ce colis n’a pas de référence logistique.');
});

it('enforces the public tracking rate limit', function (): void {
    $route = apiParcelScenario();
    extract($route);
    $parcel = apiCreatePaidParcel($this, $route, $agent, $sender);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
    for ($i = 0; $i < 15; $i++) {
        $this->getJson('/api/v1/parcels/tracking/'.$parcel->reference)->assertOk();
    }

    $this->getJson('/api/v1/parcels/tracking/'.$parcel->reference)
        ->assertTooManyRequests()
        ->assertJsonPath('message', 'Trop de tentatives. Réessayez dans un instant.');
});
