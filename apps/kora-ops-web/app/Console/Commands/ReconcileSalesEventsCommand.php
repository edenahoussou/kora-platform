<?php

namespace App\Console\Commands;

use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Payments\Data\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Ticketing\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

final class ReconcileSalesEventsCommand extends Command
{
    protected $signature = 'analytics:reconcile {day : YYYY-MM-DD in the application timezone}';

    protected $description = 'Count sales milestones locally without exporting customer or transaction data';

    public function handle(): int
    {
        $day = (string) $this->argument('day');
        if (Validator::make(['day' => $day], ['day' => 'required|date_format:Y-m-d'])->fails()) {
            $this->error('Date attendue au format AAAA-MM-JJ.');

            return self::FAILURE;
        }

        $start = CarbonImmutable::parse($day)->startOfDay();
        $end = $start->addDay();
        $payments = Payment::query()->where('payments.status', PaymentStatus::Confirmed)
            ->where('payments.provider', '!=', 'fake')
            ->where('payments.confirmed_at', '>=', $start)->where('payments.confirmed_at', '<', $end);
        $events = ParcelEvent::query()->where('observed_at', '>=', $start)->where('observed_at', '<', $end);

        $counts = [
            'bus_booking_paid' => (clone $payments)->whereNotNull('reservation_id')->distinct()->count('reservation_id'),
            'bus_ticket_issued' => Ticket::query()->where('issued_at', '>=', $start)->where('issued_at', '<', $end)->count(),
            'parcel_preregistered' => (clone $events)->where('kind', 'preregistered')->where('channel', 'customer')->distinct()->count('parcel_id'),
            'parcel_weighed' => (clone $events)->where('kind', 'weighed')->distinct()->count('parcel_id'),
            'parcel_paid' => (clone $payments)->join('parcel_charges as charges', 'charges.settled_payment_id', '=', 'payments.id')
                ->whereColumn('charges.id', 'payments.parcel_charge_id')->where('charges.return_leg', false)
                ->distinct()->count('charges.parcel_id'),
        ];

        foreach ($counts as $event => $count) {
            $this->line($event.'='.$count);
        }

        return self::SUCCESS;
    }
}
