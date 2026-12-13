<?php

namespace App\Modules\Parcels\Data;

use App\Modules\Support\Enums\Concerns\HasEnumUtilities;

enum ParcelTariffVersionStatus: string
{
    use HasEnumUtilities;

    case Draft = 'draft';
    case Published = 'published';
}
