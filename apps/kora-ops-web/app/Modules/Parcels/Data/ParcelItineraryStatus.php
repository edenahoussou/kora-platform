<?php

namespace App\Modules\Parcels\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

enum ParcelItineraryStatus: string
{
    use HasEnumUtilities;

    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case NeedsReplan = 'needs_replan';
    case Superseded = 'superseded';
}
