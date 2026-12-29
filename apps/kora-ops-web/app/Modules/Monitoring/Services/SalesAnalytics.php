<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

final class SalesAnalytics
{
    private const EVENTS = [
        'bus_booking_paid', 'bus_ticket_issued', 'parcel_preregistered', 'parcel_weighed', 'parcel_paid',
        'payment_attempted', 'payment_failed', 'payment_confirmed',
        'search_performed', 'payment_method_offered', 'payment_method_selected', 'sale_error',
    ];

    public function context(User $user, ?string $route): ?string
    {
        $channel = match ($route) {
            'sale', 'sale.parcels.guichet' => 'counter',
            'kora-point.sale' => 'kora_point',
            'company-portal.sale.index' => 'company_portal',
            default => null,
        };
        if (! $channel || ! $this->project()) {
            return null;
        }

        return Crypt::encryptString(json_encode([
            'user' => $user->getKey(), 'project' => $this->project(), 'until' => now()->addHours(2)->timestamp,
            'channel' => $channel, 'product' => $route === 'sale.parcels.guichet' ? 'parcel' : 'bus',
            'journey' => Uuid::uuid4()->toString(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return Builder<Payment> */
    public static function settledPayments(): Builder
    {
        return Payment::query()->where('payments.status', PaymentStatus::Confirmed)
            ->whereNotNull('payments.confirmed_at')->whereNull('payments.failure_code')
            ->where('payments.provider', '!=', 'fake');
    }

    public function project(): ?string
    {
        $environment = config('analytics.environment');
        if (config('analytics.enabled') !== true || ! in_array($environment, ['staging', 'production'], true)
            || $environment !== config('analytics.project') || ! filled(config('analytics.key'))
            || ! in_array(config('analytics.region'), ['eu', 'us'], true)) {
            return null;
        }

        return hash('sha256', $environment.':'.config('analytics.region').':'.config('analytics.key'));
    }

    /** @param array<string,mixed> $fields */
    public function record(string $event, string $product, int|string $journey, int|string $source, array $fields = []): void
    {
        $project = $this->project();
        if ($project === null || ! in_array($event, self::EVENTS, true) || ! in_array($product, ['bus', 'parcel'], true)) {
            return;
        }

        $properties = ['product' => $product, 'environment' => config('analytics.environment')];
        foreach ([
            'channel' => ['online', 'counter', 'mobile', 'ops', 'onboard', 'company_portal', 'kora_point', 'customer', 'payment'],
            'role' => array_column(SystemRole::cases(), 'value'),
            'method' => ['mobile_money', 'wallet', 'cash', 'company_credit'],
            'provider' => ['mtn_momo', 'kkiapay', 'fedapay', 'wallet', 'cash'],
            'reason' => ['failed', 'cancelled', 'expired', 'network', 'validation', 'unavailable'],
        ] as $key => $allowed) {
            if (in_array($fields[$key] ?? null, $allowed, true)) {
                $properties[$key] = $fields[$key];
            }
        }
        if (isset($fields['results']) && is_int($fields['results'])) {
            $properties['results'] = min(1000, max(0, $fields['results']));
        }
        if (isset($fields['agency']) && is_int($fields['agency'])) {
            $properties['agency'] = hash_hmac('sha256', $project.':agency:'.$fields['agency'], config('app.key'));
        }
        $browser = $fields['browser'] ?? request()->header('X-Sales-Journey');
        if (is_string($browser) && Uuid::isValid($browser) && request()->user() instanceof User) {
            $properties['web_journey'] = hash_hmac('sha256', $project.':'.$product.':'.request()->user()->getKey().':'.$browser, config('app.key'));
            $properties['platform'] = 'web';
        }
        $opaque = hash_hmac('sha256', "$project:$product:$journey", config('app.key'));
        $uuid = Uuid::uuid5(Uuid::NAMESPACE_URL, "$opaque:$event:$source")->toString();
        $time = now();
        DB::afterCommit(static function () use ($uuid, $project, $event, $opaque, $properties, $time): void {
            try {
                DB::table('sales_metrics')->insertOrIgnore([
                    'uuid' => $uuid, 'project' => $project, 'event' => $event, 'journey' => $opaque,
                    'properties' => json_encode($properties, JSON_THROW_ON_ERROR), 'occurred_at' => $time, 'available_at' => $time,
                ]);
            } catch (Throwable) {
                Log::warning('Sales metric could not be stored.');
            }
        });
    }
}
