<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Services\NotificationLogRecorder;
use App\Modules\Notifications\Services\SeasonGreetingAudience;
use App\Modules\Notifications\Services\Sms\SmsClientContract;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * Bulk greeting, capped so the SMS provider does not take it for spam.
 *
 * The cap holds even when a stalled queue releases many jobs at once: the
 * excess waits for the next minute. Nothing leaves after the day is over.
 */
class SendSeasonGreetingSmsJob extends SendSmsJob
{
    public const RATE_LIMITER = 'season-greeting-sms';

    /** Waiting for the cap counts as an attempt, so only real failures are bounded. */
    public int $maxExceptions = 3;

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RateLimited(self::RATE_LIMITER)];
    }

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now(SeasonGreetingAudience::TIMEZONE)->endOfDay();
    }

    public function handle(SmsClientContract $client, NotificationLogRecorder $recorder): void
    {
        // The traveller may have asked for erasure since the job was queued.
        if (app(SeasonGreetingAudience::class)->hasErasureRequest([$this->recipient])) {
            return;
        }

        parent::handle($client, $recorder);
    }
}
