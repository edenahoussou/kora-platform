<?php

use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('settles a receivable once when two remittances race on PostgreSQL', function (): void {
    if (DB::getDriverName() !== 'pgsql' || ! str_starts_with(DB::connection()->getDatabaseName(), 'kora_test_')) {
        $this->markTestSkipped('Requires the temporary PostgreSQL database created by scripts/test-pgsql.sh.');
    }

    $this->seed(KoraBusRolePermissionSeeder::class);
    config(['kora.departures.onboard_sales_enabled' => true]);

    $conductor = onboardSaleUser('conductor');
    $manager = onboardSaleUser('agency_manager', $conductor->agency_id);
    $world = onboardSaleWorld($conductor);

    // Une seule créance espèces de 4500 pour deux reversements concurrents.
    Queue::fake();
    $reservationUuid = onboardHeldReservation(
        $world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2],
    );
    onboardPay($world['departure'], $conductor, $reservationUuid)->assertCreated();
    $receivable = OnboardReceivable::query()->sole();

    $worker = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$manager = App\Models\User::query()->where('uuid', $argv[1])->firstOrFail();
$conductor = App\Models\User::query()->where('uuid', $argv[2])->firstOrFail();
fwrite(STDERR, "ready\n");
try {
    $result = app(App\Modules\Departures\Actions\RecordOnboardRemittanceAction::class)
        ->execute($manager, $conductor, 4500, null);
    echo json_encode(['outcome' => 'ok', 'remittance' => $result['remittance']->uuid]);
} catch (Illuminate\Validation\ValidationException $exception) {
    echo json_encode(['outcome' => 'validation', 'errors' => array_keys($exception->errors())]);
}
CODE;

    $workers = [];
    DB::beginTransaction();
    try {
        OnboardReceivable::query()->lockForUpdate()->findOrFail($receivable->getKey());
        for ($index = 0; $index < 2; $index++) {
            $process = new Process([PHP_BINARY, '-r', $worker, $manager->uuid, $conductor->uuid], base_path(), timeout: 35);
            $process->start();
            $workers[] = $process;
        }
        $deadline = microtime(true) + 15;
        do {
            $ready = count(array_filter($workers, fn (Process $process): bool => str_contains($process->getErrorOutput(), 'ready')));
            if ($ready !== 2) {
                usleep(50000);
            }
        } while ($ready !== 2 && microtime(true) < $deadline);
        expect($ready)->toBe(2);
        expect($workers[0]->isRunning())->toBeTrue()->and($workers[1]->isRunning())->toBeTrue();
    } finally {
        DB::rollBack();
    }

    $outcomes = [];
    foreach ($workers as $process) {
        expect($process->wait())->toBe(0, $process->getErrorOutput());
        $outcomes[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['outcome'];
    }

    sort($outcomes);
    expect($outcomes)->toBe(['ok', 'validation']);

    $receivable->refresh();
    expect(OnboardRemittance::query()->count())->toBe(1)
        ->and((int) $receivable->remittedAmount())->toBe(4500)
        ->and($receivable->outstandingAmount())->toBe(0)
        ->and($receivable->status->value)->toBe('settled');
});
