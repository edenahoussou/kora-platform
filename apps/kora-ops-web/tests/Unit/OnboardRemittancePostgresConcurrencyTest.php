<?php

use App\Jobs\FiscalizeReservationInvoiceJob;
use App\Jobs\SendReservationWhatsAppNotificationJob;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Departures\Actions\ConfirmOnboardRemittanceAction;
use App\Modules\Departures\Actions\RecordOnboardRemittanceAction;
use App\Modules\Departures\Actions\RejectOnboardRemittanceAction;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\Settings\Settings\OperationsSettings;
use Database\Seeders\KoraBusRolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('serializes competing onboard payments, remittances and reconciliations on PostgreSQL', function (): void {
    if (DB::getDriverName() !== 'pgsql' || ! str_starts_with(DB::connection()->getDatabaseName(), 'kora_test_')) {
        $this->markTestSkipped('Requires the temporary PostgreSQL database created by scripts/test-pgsql.sh.');
    }

    $this->seed(KoraBusRolePermissionSeeder::class);
    app(OperationsSettings::class)->onboardSalesEnabled = true;

    $conductor = onboardSaleUser('conductor', Agency::factory()->create()->id);
    $manager = onboardSaleUser('agency_manager', $conductor->agency_id);
    onboardCashSession($manager);
    $world = onboardSaleWorld($conductor);

    // Une seule créance espèces de 4500 pour deux reversements concurrents.
    Queue::fake([FiscalizeReservationInvoiceJob::class, SendReservationWhatsAppNotificationJob::class]);
    $reservationUuid = onboardHeldReservation(
        $world['departure'], $conductor, $world['seats'][0], $world['stops'][0], $world['stops'][2],
    );
    onboardPay($world['departure'], $conductor, $reservationUuid)->assertCreated();
    $receivable = OnboardReceivable::query()->where('conductor_user_id', $conductor->id)->sole();

    $race = function (Builder $lock, array $tasks) use ($manager, $conductor): array {
        $worker = <<<'CODE'
use App\Models\User;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Departures\Actions\ConfirmOnboardRemittanceAction;
use App\Modules\Departures\Actions\RecordOnboardRemittanceAction;
use App\Modules\Departures\Actions\RecordOnboardSalePaymentAction;
use App\Modules\Departures\Actions\RejectOnboardRemittanceAction;
use App\Modules\Departures\Actions\VerifyOnboardMomoAction;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Validation\ValidationException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$manager = User::where('uuid', $argv[1])->firstOrFail();
$conductor = User::where('uuid', $argv[2])->firstOrFail();
$operation = $argv[3];
$target = $argv[4];
if (in_array($operation, ['confirm', 'reject'], true)) {
    $remittance = OnboardRemittance::where('uuid', $target)->firstOrFail();
}
if (in_array($operation, ['verified', 'rejected'], true)) {
    $receivable = OnboardReceivable::where('uuid', $target)->firstOrFail();
}
fwrite(STDERR, "ready\n");
try {
    match ($operation) {
        'declare' => app(RecordOnboardRemittanceAction::class)->execute($manager, $conductor, 4500, null),
        'confirm' => app(ConfirmOnboardRemittanceAction::class)->execute($manager, $remittance, null, null),
        'reject' => app(RejectOnboardRemittanceAction::class)->execute($manager, $remittance, 'Contestée'),
        'verified', 'rejected' => app(VerifyOnboardMomoAction::class)->execute(
            $manager, $receivable, OnboardMomoVerificationStatus::from($operation), null
        ),
        'deposit' => app(RecordOnboardSalePaymentAction::class)->execute(
            Departure::where('uuid', $argv[5])->firstOrFail(),
            Reservation::where('uuid', $target)->firstOrFail(),
            $conductor,
            [
                'method' => 'mobile_money',
                'amount' => 4500,
                'provider_reference' => 'CONCURRENT',
                'mobile_money_network' => 'mtn_momo',
                'payer_phone' => '+22997000100',
                'idempotency_key' => $target,
            ],
        ),
    };
    echo json_encode(['outcome' => 'ok']);
} catch (ValidationException $exception) {
    echo json_encode(['outcome' => 'validation', 'errors' => array_keys($exception->errors())]);
}
CODE;

        $workers = [];
        DB::beginTransaction();
        try {
            $lock->lockForUpdate()->get();
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $worker, $manager->uuid, $conductor->uuid, ...$tasks[$index]], base_path(), timeout: 35);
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

        return $outcomes;
    };
    $lock = OnboardReceivable::query()->whereKey($receivable->id);
    expect($race(clone $lock, [['declare', ''], ['declare', '']]))->toBe(['ok', 'validation']);
    $remittance = OnboardRemittance::query()->where('conductor_user_id', $conductor->id)->sole();
    expect($receivable->availableAmount())->toBe(0)->and($receivable->outstandingAmount())->toBe(4500);
    $reject = app(RejectOnboardRemittanceAction::class);
    $confirm = app(ConfirmOnboardRemittanceAction::class);
    $record = app(RecordOnboardRemittanceAction::class);
    $reject->execute($manager, $remittance, 'Remise à fractionner');
    $tasks = [];
    foreach ([2000, 2500] as $amount) {
        $part = $record->execute($manager, $conductor, $amount, null)['remittance'];
        $confirm->execute($conductor, $part, null, null);
        $tasks[] = ['confirm', $part->uuid];
    }
    expect($race(clone $lock, $tasks))->toBe(['ok', 'ok']);
    expect($receivable->refresh()->status->value)->toBe('settled')->and($receivable->outstandingAmount())->toBe(0);

    $second = onboardHeldReservation($world['departure'], $conductor, $world['seats'][1], $world['stops'][0], $world['stops'][2]);
    onboardPay($world['departure'], $conductor, $second)->assertCreated();
    $pending = $record->execute($manager, $conductor, 4500, null)['remittance'];
    $confirm->execute($conductor, $pending, null, null);
    expect($race(OnboardRemittance::query()->whereKey($pending->id), [['confirm', $pending->uuid], ['reject', $pending->uuid]]))->toBe(['ok', 'validation']);

    $world = onboardSaleWorld($conductor);
    $tasks = [];
    foreach ($world['seats'] as $seat) {
        $uuid = onboardHeldReservation($world['departure'], $conductor, $seat, $world['stops'][0], $world['stops'][2]);
        $tasks[] = ['deposit', $uuid, $world['departure']->uuid];
    }
    expect($race(Reservation::query()->whereIn('uuid', array_column($tasks, 1)), $tasks))->toBe(['ok', 'validation']);
    $momo = OnboardReceivable::query()->where('conductor_user_id', $conductor->id)->where('kind', 'momo_declared')->sole();
    expect($race(OnboardReceivable::query()->whereKey($momo->id), [['verified', $momo->uuid], ['rejected', $momo->uuid]]))->toBe(['ok', 'validation']);
    expect($momo->refresh()->status->value)->toBe($momo->verification_status->value === 'verified' ? 'settled' : 'pending');
    expect(Activity::query()->where('subject_type', $momo->getMorphClass())->where('subject_id', $momo->id)->whereIn('event', ['momo_verified', 'momo_rejected'])->count())->toBe(1);
});
