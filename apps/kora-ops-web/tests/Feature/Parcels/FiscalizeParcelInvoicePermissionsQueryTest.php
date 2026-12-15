<?php

use App\Models\User;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Fiscalization\Models\FiscalInvoice;
use App\Modules\Fiscalization\Services\EmecfInvoiceSnapshotService;
use App\Modules\Fiscalization\Services\FiscalSyncAttemptRecorder;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\Notifications\Models\OpsNotification;
use App\Modules\Notifications\Models\OpsNotificationEvent;
use App\Modules\Parcels\Jobs\FiscalizeParcelInvoiceJob;
use App\Modules\Settings\Settings\IntegrationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Sentry KORA-OPS-WEB-1M : N+1 sur `permissions` / `model_has_permissions`
 * pendant FiscalizeParcelInvoiceJob. Le job ne lit aucune permission : c'est
 * l'alerte de fiscalisation échouée (FiscalInvoiceObserver → OpsNotifier →
 * OpsNotificationRecipientResolver) qui filtrait les destinataires avec
 * `$user->can()`, une requête Spatie par utilisateur actif.
 */

beforeEach(function (): void {
    $this->seed(KoraBusRolePermissionSeeder::class);
    Queue::fake([FiscalizeParcelInvoiceJob::class]);
    // La fiscalisation doit être active quel que soit le jeton de l'environnement.
    $settings = app(IntegrationsSettings::class);
    $settings->emecfEnabled = true;
    $settings->save();
});

/**
 * Fait échouer la fiscalisation d'un colis payé (e-MECeF non configuré),
 * exactement le chemin de l'alerte Sentry, et renvoie la facture, les
 * destinataires créés et les requêtes SQL touchant aux permissions.
 *
 * @param  array<string, mixed>  $scenario  Scénario colis partagé (apiParcelScenario()).
 * @return array{invoice: FiscalInvoice, recipients: list<User>, permissionQueries: list<string>}
 */
function runFiscalizationFailure(array $scenario, int $recipients): array
{
    $settings = app(IntegrationsSettings::class);
    $settings->emecfToken = null;
    $settings->emecfDefaultIfu = '0000000000000';
    $settings->save();

    apiCreatePaidParcel(test(), $scenario, $scenario['agent'], $scenario['sender']);

    $created = [];
    for ($i = 0; $i < $recipients; $i++) {
        $created[] = User::factory()->create(['status' => UserStatus::Active->value])
            ->givePermissionTo(['fiscalization.view', 'notifications.view']);
    }

    $invoice = FiscalInvoice::query()->whereNotNull('parcel_charge_id')->latest('id')->firstOrFail();

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        (new FiscalizeParcelInvoiceJob($invoice->id))->handle(
            app(IntegrationsSettings::class),
            app(FiscalSyncAttemptRecorder::class),
            app(EmecfInvoiceSnapshotService::class),
        );
    } catch (Throwable) {
        // e-MECeF non configuré : la facture passe en échec, c'est le cas observé.
    }

    $permissionQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'permissions'))
        ->values()
        ->all();

    DB::disableQueryLog();

    return [
        'invoice' => $invoice->fresh(),
        'recipients' => $created,
        'permissionQueries' => $permissionQueries,
    ];
}

test('permission lookups stay constant when the number of active users grows', function (): void {
    $scenario = apiParcelScenario();

    $small = runFiscalizationFailure($scenario, 1);
    $large = runFiscalizationFailure($scenario, 8);

    expect($small['permissionQueries'])->toHaveCount(count($large['permissionQueries']))
        ->and($large['permissionQueries'])->toHaveCount(count($small['permissionQueries']))
        ->and(count($large['permissionQueries']))->toBeLessThanOrEqual(2);

    // Ce sont des chargements de collection : un seul accès direct aux
    // permissions, avec tous les utilisateurs dans le même IN (...).
    $direct = collect($large['permissionQueries'])
        ->filter(fn (string $sql): bool => str_contains($sql, 'model_has_permissions'));

    expect($direct)->toHaveCount(1)
        ->and($direct->first())->toMatch('/\bin \(\d+(, \d+){3,},?\)/');
});

test('a failed fiscalization still notifies only users allowed to see fiscalization', function (): void {
    $result = runFiscalizationFailure(apiParcelScenario(), 2);

    expect($result['invoice']->status)->toBe(FiscalInvoiceStatus::Failed)
        ->and($result['invoice']->last_error)->toContain('e-MECeF');

    $event = OpsNotificationEvent::query()
        ->where('dedupe_key', 'fiscalization_failed:'.$result['invoice']->uuid)
        ->sole();

    $notified = OpsNotification::query()->where('event_id', $event->id)->pluck('user_id')->all();
    $expected = array_map(static fn (User $user): int => (int) $user->id, $result['recipients']);

    sort($notified);
    sort($expected);

    expect($notified)->toBe($expected);
});

test('a user without the fiscalization permission is not a recipient', function (): void {
    $result = runFiscalizationFailure(apiParcelScenario(), 1);

    $outsider = User::factory()->create(['status' => UserStatus::Active->value])
        ->givePermissionTo('notifications.view');

    $event = OpsNotificationEvent::query()
        ->where('dedupe_key', 'fiscalization_failed:'.$result['invoice']->uuid)
        ->sole();

    expect(OpsNotification::query()->where('event_id', $event->id)->where('user_id', $outsider->id)->exists())->toBeFalse()
        ->and(OpsNotification::query()->where('event_id', $event->id)->where('user_id', $result['recipients'][0]->id)->exists())->toBeTrue();
});
