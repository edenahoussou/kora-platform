<?php

namespace App\Console\Commands;

use App\Modules\Monitoring\Services\SalesAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SendSalesMetricsCommand extends Command
{
    protected $signature = 'analytics:send';

    protected $description = 'Deliver a bounded batch of committed, pseudonymous sales milestones';

    public function handle(SalesAnalytics $analytics): int
    {
        $project = $analytics->project();
        if ($project === null) {
            return self::SUCCESS;
        }
        $table = DB::table('sales_metrics')->where('project', $project);
        (clone $table)->where('occurred_at', '<', now()->subDays(30))->delete();
        $rows = DB::transaction(function () use ($table) {
            $rows = (clone $table)->where('available_at', '<=', now())->orderBy('occurred_at')->limit(100)->lockForUpdate()->get();
            (clone $table)->whereIn('uuid', $rows->pluck('uuid'))->update(['available_at' => now()->addMinutes(2)]);

            return $rows;
        });
        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }

        try {
            $batch = $rows->map(fn ($row) => [
                'event' => $row->event, 'uuid' => $row->uuid,
                'timestamp' => CarbonImmutable::parse($row->occurred_at)->utc()->toISOString(),
                'properties' => [
                    'distinct_id' => $row->journey, '$process_person_profile' => false,
                    '$insert_id' => $row->uuid, '$geoip_disable' => true,
                ] + json_decode($row->properties, true, flags: JSON_THROW_ON_ERROR),
            ]);
            $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post('https://'.config('analytics.region').'.i.posthog.com/batch/', [
                    'api_key' => config('analytics.key'), 'batch' => $batch->all(),
                ]);
            $sent = $response->successful() && $response->json('status') === 1;
        } catch (Throwable) {
            $sent = false;
        }
        if ($sent) {
            $table->whereIn('uuid', $rows->pluck('uuid'))->update(['sent_at' => now(), 'available_at' => null]);

            return self::SUCCESS;
        }
        foreach ($rows as $row) {
            (clone $table)->where('uuid', $row->uuid)->whereNull('sent_at')->update([
                'attempts' => $row->attempts + 1,
                'available_at' => now()->addMinutes(min(60, 2 ** min(6, $row->attempts))),
            ]);
        }
        $this->error('Sales analytics delivery deferred.');

        return self::FAILURE;
    }
}
