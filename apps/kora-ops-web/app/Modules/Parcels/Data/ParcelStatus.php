<?php

namespace App\Modules\Parcels\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

enum ParcelStatus: string
{
    use HasEnumUtilities;

    case Preregistered = 'preregistered';
    case Weighed = 'weighed';
    case Refused = 'refused';
    case CancellationPending = 'cancellation_pending';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Registered = 'registered';
    case Ready = 'ready';
    case Assigned = 'assigned';
    case Loaded = 'loaded';
    case InTransit = 'in_transit';
    case Arrived = 'arrived';
    case Available = 'available';
    case Withdrawn = 'withdrawn';
    case ReturnPending = 'return_pending';
    case ReturnTransit = 'return_transit';
    case ReturnArrived = 'return_arrived';
    case Returned = 'returned';
}
