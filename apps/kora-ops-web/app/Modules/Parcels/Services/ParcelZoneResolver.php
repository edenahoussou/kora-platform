<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Parcels\Data\ParcelPricingZone;

/**
 * Maps a corridor to the distance band used by the tariff grid.
 *
 * Only the band is derived here. No multiplier, surcharge or customs provision
 * is computed: those rates are still pending arbitration, so money never
 * depends on this class yet.
 */
class ParcelZoneResolver
{
    /**
     * Country pairs taken from the lead's grid (§IV). A pair that is missing
     * from this table is left without a zone until the corridor catalogue is
     * completed, and a national corridor never gets one.
     *
     * @var array<string, ParcelPricingZone>
     */
    private const PAIRS = [
        'BJ-TG' => ParcelPricingZone::A,
        'GH-TG' => ParcelPricingZone::A,
        'BJ-GH' => ParcelPricingZone::B,
        'BJ-CI' => ParcelPricingZone::C,
        'CI-TG' => ParcelPricingZone::C,
        'CI-GH' => ParcelPricingZone::C,
    ];

    public function forCountries(?string $originCountry, ?string $destinationCountry): ?ParcelPricingZone
    {
        $origin = $this->normalize($originCountry);
        $destination = $this->normalize($destinationCountry);

        if ($origin === null || $destination === null || $origin === $destination) {
            return null;
        }

        $key = implode('-', [min($origin, $destination), max($origin, $destination)]);

        return self::PAIRS[$key] ?? null;
    }

    /** @return list<string> */
    public function knownPairs(): array
    {
        return array_keys(self::PAIRS);
    }

    private function normalize(?string $country): ?string
    {
        $value = strtoupper(trim((string) $country));

        return $value === '' ? null : $value;
    }
}
