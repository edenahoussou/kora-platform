<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Booking\Models\Reservation;
use App\Modules\Parcels\Models\ParcelCharge;
use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SalesMetricObserver
{
    public function __construct(private SalesAnalytics $analytics) {}

    public function created(Payment|Ticket|ParcelEvent $model): void
    {
        $this->schedule($model, true);
    }

    public function updated(Payment|Ticket|ParcelEvent $model): void
    {
        if ($model->wasChanged(['status', 'issued_at', 'failure_code', 'confirmed_at'])) {
            $this->schedule($model, false);
        }
    }

    private function schedule(Payment|Ticket|ParcelEvent $model, bool $created): void
    {
        if ($this->analytics->project() === null) {
            return;
        }
        // Capture the transition now. Eloquent can reuse the same instance before commit.
        $snapshot = clone $model;
        DB::afterCommit(function () use ($snapshot, $created): void {
            try {
                $this->capture($snapshot, $created);
            } catch (Throwable) {
                Log::warning('Sales milestone unavailable.');
            }
        });
    }

    private function capture(Payment|Ticket|ParcelEvent $model, bool $created): void
    {
        if ($model instanceof ParcelEvent) {
            $event = match ($model->kind) {
                'preregistered' => $model->channel === 'customer' ? 'parcel_preregistered' : null,
                'weighed' => 'parcel_weighed',
                default => null,
            };
            if ($event !== null) {
                $this->analytics->record($event, 'parcel', $model->parcel_id, $model->parcel_id, ['channel' => $model->channel]);
            }

            return;
        }
        if ($model instanceof Ticket) {
            if ($model->issued_at !== null && SalesAnalytics::settledPayments()->where('reservation_id', $model->reservation_id)->exists()) {
                $this->analytics->record('bus_ticket_issued', 'bus', $model->reservation_id, $model->id);
            }

            return;
        }
        if ($model->provider === 'fake') {
            return;
        }
        $product = $model->parcel_charge_id ? 'parcel' : 'bus';
        $id = $model->parcel_charge_id
            ? ParcelCharge::query()->whereKey($model->parcel_charge_id)->where('return_leg', false)->value('parcel_id')
            : $model->reservation_id;
        if ($id === null) {
            return;
        }
        $fields = ['method' => $model->method?->value, 'provider' => $model->provider];
        if ($product === 'bus') {
            $reservation = Reservation::query()->whereKey($id)->first();
            $fields['channel'] = $reservation?->origin_kora_point_id ? 'kora_point' : $reservation?->channel?->value;
        }
        if ($created) {
            $this->analytics->record('payment_attempted', $product, $id, $model->id, $fields);
        }
        if ($model->status === PaymentStatus::Confirmed && $model->failure_code === null && $model->confirmed_at !== null) {
            if ($product === 'parcel' && ! ParcelCharge::query()->whereKey($model->parcel_charge_id)->where('settled_payment_id', $model->id)->exists()) {
                return;
            }
            $this->analytics->record($product === 'bus' ? 'bus_booking_paid' : 'parcel_paid', $product, $id, $id, $fields);
            $this->analytics->record('payment_confirmed', $product, $id, $model->id, $fields);
        } elseif (in_array($model->status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true)) {
            $this->analytics->record('payment_failed', $product, $id, $model->id, $fields + ['reason' => $model->status->value]);
        }
    }
}
