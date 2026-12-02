<?php

namespace App\Modules\Parcels\Data;

/**
 * Distance band applied to cross-border parcels.
 *
 * A null zone means a national parcel: no multiplier applies. The multipliers
 * themselves are deliberately absent — they stay pending arbitration, so this
 * enum only names the band that a corridor belongs to.
 */
enum ParcelPricingZone: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $zone): string => $zone->value, self::cases());
    }
}
