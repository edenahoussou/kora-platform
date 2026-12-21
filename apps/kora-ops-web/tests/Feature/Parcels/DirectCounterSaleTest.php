<?php

use App\Models\User;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelOutbox;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelTariffVersionManager;
use App\Modules\Payments\Models\AgencyPaymentAccount;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
});

test('counter view renders inertia page with preloaded props', function (): void {
    $scenario = apiParcelScenario();

    $this->actingAs($scenario['agent'], 'web')
        ->get('/record/parcel/guichet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('parcel-guichet')
            ->has('depositHub')
            ->has('destinations')
            ->has('goodsCategories')
            ->has('cashSession')
            ->has('highValueThresholdFcfa')
            ->where('depositHub.uuid', $scenario['origin']->uuid)
            ->where('canCollectPayment', true),
        );
});

test('the counter resumes a scoped preregistration from its URL and refuses replays after payment', function (): void {
    $scenario = apiParcelScenario();
    $agent = $scenario['agent'];
    $input = apiParcelPayload($scenario, ['weight_grams' => 2500, 'declared_value' => 5000]);
    $parcel = app(ParcelIntake::class)->createForDeposit($scenario['origin'], $scenario['destination'], $agent, $input, true);
    $url = route('sale.parcels.guichet', ['preregistration' => $parcel->uuid]);
    $queueUrl = '/parcels/data?'.http_build_query(['counter_hub' => $scenario['origin']->uuid, 'reference' => $parcel->reference]);

    $this->actingAs($agent, 'web')->getJson($queueUrl)
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.can_resume', true)
        ->assertJsonMissingPath('data.0.sender_phone');

    for ($visit = 0; $visit < 2; $visit++) {
        $this->get($url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('parcel-guichet')
                ->where('preregistration.uuid', $parcel->uuid)
                ->where('preregistration.destination_hub_uuid', $scenario['destination']->uuid)
                ->where('preregistration.sender_phone', $input['sender_phone'])
                ->where('preregistration.recipient_phone', $input['recipient_phone'])
                ->where('preregistration.weight_grams', 2500)
                ->where('preregistration.declared_value', 5000));
    }

    $destinationAgent = User::factory()->create(['agency_id' => $scenario['destination']->agency_id])->assignRole('agency_agent');
    $this->actingAs($destinationAgent, 'web')->get($url)->assertNotFound();
    $this->getJson($queueUrl)->assertForbidden();

    $this->actingAs($agent, 'web');
    $parcel->update(['expires_at' => now()->subMinute()]);
    $this->get($url)->assertConflict();
    $this->getJson($queueUrl)->assertOk()->assertJsonPath('meta.total', 0);
    $expiresAt = now()->addHour()->startOfSecond();
    $parcel->update(['expires_at' => $expiresAt]);
    expect($parcel->refresh()->expires_at->equalTo($expiresAt))->toBeTrue();

    $sale = [
        'idempotency_key' => (string) Str::uuid(),
        'preregistered_parcel_uuid' => $parcel->uuid,
        'security_declaration' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 10000,
        'sender_notify' => false,
        'recipient_notify' => false,
        'free_deposit' => true,
    ] + $input;
    $this->postJson('/parcels/data/direct-sale', $sale)->assertCreated()->assertJsonPath('data.parcel.uuid', $parcel->uuid);
    $this->get($url)->assertConflict();
    $this->postJson('/parcels/data/direct-sale', $sale)->assertConflict();
    $this->getJson($queueUrl)->assertOk()->assertJsonPath('meta.total', 0);
    expect(Parcel::query()->count())->toBe(1);
});

test('direct counter sale atomically intakes, inspects, pays and assigns parcel', function (): void {
    $scenario = apiParcelScenario();
    $scheduledDeparture = Departure::query()
        ->where('status', DepartureStatus::Scheduled)
        ->firstOrFail();
    $idempotencyKey = (string) Str::uuid();

    $payload = [
        'idempotency_key' => $idempotencyKey,
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 5000,
        'sender_name' => 'Bio Salifou',
        'depositor_name' => 'Déposant de recette',
        'sender_phone' => '+2290197000000',
        'sender_notify' => true,
        'recipient_name' => 'Ousmane Traore',
        'recipient_phone' => '+2290196000000',
        'recipient_notify' => true,
        'contents' => 'Carton de vivres',
        'declared_value' => 50000,
        'dimensions' => 'Carton M (35 × 25 × 15 cm)',
        'security_declaration' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 10000,
        'itinerary_departure_uuids' => [$scheduledDeparture->uuid],
        'free_deposit' => false,
    ];

    $this->actingAs($scenario['ops'], 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertForbidden()
        ->assertJsonPath('message', 'L’encaissement nécessite un profil de guichet rattaché à une agence.');
    expect(Parcel::query()->count())->toBe(0);

    $response = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertCreated();

    $response->assertJsonStructure([
        'data' => [
            'parcel' => [
                'uuid',
                'reference',
                'status',
                'sender_name',
                'recipient_name',
                'weight_grams',
            ],
            'quote' => [
                'total',
                'net',
                'tax',
                'currency',
                'components',
            ],
            'payment' => [
                'uuid',
                'method',
                'amount',
                'change_amount',
            ],
            'documents' => [
                'label_url',
                'label_pdf_url',
                'receipt_url',
                'thermal_receipt_url',
            ],
        ],
    ]);

    $data = $response->json('data');
    expect($data['parcel']['reference'])->toStartWith('KC-')
        ->and($data['payment']['method'])->toBe('cash')
        ->and($data['payment']['change_amount'])->toBe(10000 - $data['quote']['total']);

    $parcel = Parcel::query()->where('uuid', $data['parcel']['uuid'])->firstOrFail();
    expect($parcel->status)->toBeIn([ParcelStatus::Ready, ParcelStatus::Assigned])
        ->and($parcel->charges)->toHaveCount(1)
        ->and($parcel->charges->first()->settled_payment_id)->not->toBeNull();

    $certified = $this->getJson($data['documents']['receipt_url'])->assertOk()->json('data.fiscal.certified');
    $ticket = $this->get($data['documents']['thermal_receipt_url'].'?print=1')
        ->assertOk()
        ->assertViewIs('parcels.receipt-thermal')
        ->assertSee('TICKET COLIS')
        ->assertSee('5 kg')
        ->assertSee('Bio Salifou')
        ->assertSee('+2290197000000')
        ->assertSeeInOrder([$scenario['origin']->agency->name, 'TICKET COLIS', 'Encaissé le', 'Enregistré par', 'Référence de la facture', 'Bio Salifou', '+2290197000000', 'Désignation'])
        ->assertSee($scenario['agent']->name)
        ->assertSee($scenario['origin']->agency->name)
        ->assertSee('Total HT')
        ->assertSee('Total payé TTC')
        ->assertDontSee('Souche de classement')
        ->assertDontSee('Déposant de recette')
        ->assertDontSee('Ousmane Traore');

    if ($certified) {
        $ticket->assertSee('Facture normalisée');
    } else {
        $ticket->assertDontSee('Éléments de sécurité');
    }

    $messages = ParcelOutbox::query()->where('parcel_id', $parcel->id);
    $senderMessage = (clone $messages)->where('kind', 'registered')->firstOrFail();
    $formattedTotal = number_format($data['quote']['total'], 0, ',', ' ');
    expect($senderMessage->payload['phone'])->toBe($parcel->sender_phone)
        ->and($senderMessage->payload['message'])->toContain(
            "Bonjour {$parcel->sender_name},",
            $parcel->reference,
            "{$formattedTotal} FCFA",
            $scenario['originStop']->city,
            $scenario['originStop']->name,
            $scenario['destinationStop']->city,
            $scenario['destinationStop']->name,
            route('api.v1.parcels.tracking', ['reference' => $parcel->reference]),
        )
        ->not->toContain("\n");

    $recipientMessages = (clone $messages)->where('kind', 'recipient_dispatch_notice');
    expect($recipientMessages->count())->toBe(0);

    $path = "/parcels/data/{$parcel->uuid}/notify-recipient";
    $this->postJson($path)->assertAccepted()->assertJsonPath('data.status', 'queued');
    $this->postJson($path)->assertAccepted()->assertJsonPath('data.status', 'queued');

    $recipientMessage = $recipientMessages->firstOrFail();
    expect($recipientMessages->count())->toBe(1)
        ->and($recipientMessage->payload['phone'])->toBe($parcel->recipient_phone)
        ->and($recipientMessage->payload['message'])->toContain(
            "Bonjour {$parcel->recipient_name},",
            $parcel->reference,
            $scenario['originStop']->city,
            $scenario['destinationStop']->city,
        )
        ->not->toContain("\n");

});

test('direct counter sale fails when cash session is closed', function (): void {
    $scenario = apiParcelScenario();
    CashSession::query()->where('agent_id', $scenario['agent']->id)->update(['status' => 'closed']);

    $payload = [
        'idempotency_key' => (string) Str::uuid(),
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 2500,
        'sender_name' => 'Bio Salifou',
        'sender_phone' => '+2290197000000',
        'recipient_name' => 'Ousmane Traore',
        'recipient_phone' => '+2290196000000',
        'security_declaration' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 5000,
        'free_deposit' => true,
    ];

    $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertStatus(422);
});

test('direct counter sale handles free deposit properly', function (): void {
    $scenario = apiParcelScenario();
    $idempotencyKey = (string) Str::uuid();

    $payload = [
        'idempotency_key' => $idempotencyKey,
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 2500,
        'sender_name' => 'Amina Diallo',
        'sender_phone' => '+2290198000000',
        'recipient_name' => 'Koffi Mensah',
        'recipient_phone' => '+2290195000000',
        'security_declaration' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 5000,
        'free_deposit' => true,
    ];

    $response = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertCreated();

    $data = $response->json('data');
    $parcel = Parcel::query()->where('uuid', $data['parcel']['uuid'])->firstOrFail();
    expect($parcel->status)->toBe(ParcelStatus::Ready)
        ->and($parcel->assignments)->toHaveCount(0);
});

test('direct counter sale requires approval for high-value parcel', function (): void {
    $scenario = apiParcelScenario();
    $manager = User::factory()->create(['agency_id' => $scenario['origin']->agency_id])->assignRole('agency_manager');
    $session = CashSession::factory()->create(['agent_id' => $manager->id, 'agency_id' => $scenario['origin']->agency_id]);
    CashLedger::factory()->create(['cash_session_id' => $session->id]);

    $payload = [
        'idempotency_key' => (string) Str::uuid(),
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 5000,
        'sender_name' => 'Dr Mensah',
        'sender_phone' => '+2290197000000',
        'recipient_name' => 'Ousmane Traore',
        'recipient_phone' => '+2290196000000',
        'security_declaration' => true,
        'declared_value' => 500000,
        'tariff_reason' => 'Équipement médical de haute valeur',
        'approve_tariff' => true,
        'payment_method' => 'cash',
        'cash_received_amount' => 100000,
        'free_deposit' => true,
    ];

    $response = $this->actingAs($manager, 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertCreated();

    $data = $response->json('data');
    $parcel = Parcel::query()->where('uuid', $data['parcel']['uuid'])->firstOrFail();
    expect($parcel->declared_value)->toBe(500000)
        ->and($parcel->status)->toBe(ParcelStatus::Ready);
});

test('direct counter sale stores and prices catalogue out-of-gauge items', function (): void {
    $scenario = apiParcelScenario();
    $version = activeParcelTariffForTest();
    foreach (['VELO' => 2500, 'SIEGE' => 3000] as $code => $price) {
        $version->rules()->create([
            'kind' => 'out_of_gauge', 'scope' => 'national', 'item_code' => $code,
            'amount_fcfa' => $price, 'active' => true,
        ]);
    }

    $payload = [
        'idempotency_key' => (string) Str::uuid(),
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 25000,
        'sender_name' => 'Bio Salifou',
        'sender_phone' => '+2290197000000',
        'recipient_name' => 'Ousmane Traore',
        'recipient_phone' => '+2290196000000',
        'contents' => '1 vélo et 2 chaises',
        'declared_value' => 50000,
        'security_declaration' => true,
        'is_out_of_gauge' => true,
        'out_of_gauge_items' => [
            ['code' => 'VELO', 'quantity' => 1],
            ['code' => 'SIEGE', 'quantity' => 2],
        ],
        'payment_method' => 'cash',
        'cash_received_amount' => 10000,
        'free_deposit' => true,
    ];

    $response = $this->actingAs($scenario['agent'], 'web')
        ->postJson('/parcels/data/direct-sale', $payload)
        ->assertCreated();

    expect($response->json('data.quote.components.transport'))->toBe(8500)
        ->and($response->json('data.quote.total'))->toBe(9500)
        ->and($response->json('data.parcel.is_out_of_gauge'))->toBeTrue()
        ->and($response->json('data.parcel.out_of_gauge_items'))->toHaveCount(2);

    $parcel = Parcel::query()->where('uuid', $response->json('data.parcel.uuid'))->firstOrFail();
    expect($parcel->out_of_gauge_item)->toContain('Vélo')
        ->and($parcel->out_of_gauge_items)->toHaveCount(2)
        ->and($parcel->charges->first()->pricing_snapshot['pricing_mode'])->toBe('out_of_gauge');
});

test('central management can preview the Cotonou counter and quote from its hub', function (string $role): void {
    $scenario = apiParcelScenario();
    $scenario['origin']->agency()->update(['code' => 'CTN']);
    $director = User::factory()->create(['agency_id' => null])->assignRole($role);

    $this->actingAs($director, 'web')
        ->get('/record/parcel/guichet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('parcel-guichet')
            ->where('depositHub.uuid', $scenario['origin']->uuid)
            ->where('canCollectPayment', false));

    $this->postJson('/parcels/data/quote', [
        'deposit_hub_uuid' => $scenario['origin']->uuid,
        'destination_hub_uuid' => $scenario['destination']->uuid,
        'weight_grams' => 5000,
    ])->assertOk()->assertJsonPath('data.total', 1500);

    $this->postJson('/parcels/data/quote', [
        'deposit_hub_uuid' => $scenario['destination']->uuid,
        'destination_hub_uuid' => $scenario['origin']->uuid,
        'weight_grams' => 5000,
    ])->assertForbidden();

    expect($director->fresh()->agency_id)->toBeNull();
})->with(['operations_director', 'commercial_director', 'daf', 'general_management', 'system_admin']);

test('the counter catalogue lists only priced active articles from the effective grid', function (): void {
    $scenario = apiParcelScenario();
    $version = activeParcelTariffForTest();
    $version->rules()->where('kind', 'out_of_gauge')->where('item_code', 'SIEGE')->update(['active' => false]);

    $draft = app(ParcelTariffVersionManager::class)
        ->createDraft($version->uuid, $scenario['ops']);
    $draft->rules()->where('kind', 'out_of_gauge')->where('item_code', 'VELO')->where('scope', 'A')
        ->update(['amount_fcfa' => 9999]);

    $payload = $this->actingAs($scenario['agent'], 'web')
        ->get('/record/parcel/guichet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('parcel-guichet')
            ->where('tariffVersionNumber', $version->version_number)
            ->has('outOfGaugeItems', 15))
        ->viewData('page');

    $items = collect($payload['props']['outOfGaugeItems'])->keyBy('code');
    expect($items->has('SIEGE'))->toBeFalse()
        ->and($items['VELO']['prices'])->toBe(['national' => null, 'A' => 3000, 'B' => 4500, 'C' => 6000]);
});

test('the parcel counter exposes cash and Mobile Money opening balances and options', function (): void {
    $scenario = apiParcelScenario();
    $agencyId = $scenario['origin']->agency_id;
    $register = CashRegister::query()->create([
        'agency_id' => $agencyId, 'code' => 'TEST-COUNTER', 'label' => 'Guichet de recette',
        'kind' => 'counter', 'status' => 'active',
    ]);
    $account = AgencyPaymentAccount::query()->create([
        'agency_id' => $agencyId, 'network' => 'mtn_momo', 'label' => 'MTN de recette',
        'account_identifier' => 'TEST-1234', 'status' => 'active',
    ]);
    $session = $scenario['ledger']->cashSession;
    $scenario['ledger']->update(['opening_balance' => 25000]);
    CashLedger::factory()->mobileMoney($account->id, $account->uuid)
        ->create(['cash_session_id' => $session->id, 'opening_balance' => 35000]);

    $this->actingAs($scenario['agent'], 'web')
        ->get('/record/parcel/guichet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('cashSession.is_open', true)
            ->where('cashSession.cash_opening_balance', 25000)
            ->where('cashSession.payment_accounts.0.uuid', $account->uuid)
            ->where('cashSession.payment_accounts.0.opening_balance', 35000));

    $session->update(['status' => 'closed']);
    $this->get('/record/parcel/guichet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('cashSession.is_open', false)
            ->where('cashSession.can_open', true)
            ->where('cashSession.cash_registers.0.uuid', $register->uuid)
            ->where('cashSession.opening_accounts.0.uuid', $account->uuid)
            ->where('cashSession.opening_accounts.0.accountIdentifier', '•••••1234')
            ->has('cashSession.payment_accounts', 0));
});
