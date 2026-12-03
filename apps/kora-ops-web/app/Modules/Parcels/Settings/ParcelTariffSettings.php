<?php

namespace App\Modules\Parcels\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Switches of the parcel tariff policy.
 *
 * The figures themselves live in the parcel_tariff_rules table, one row per
 * arbitrated figure, so the administration screen can list and version them.
 * Only scalars are stored here: spatie settings cannot cast nested arrays.
 */
final class ParcelTariffSettings extends Settings
{
    /** Master switch: while false, no amount is derived from the tariff rules. */
    public bool $engineEnabled = false;

    /** How an out-of-gauge item is charged: undecided, included or additional. */
    public string $outOfGaugeMode = 'undecided';

    /** Note recorded by the administrator with the last arbitration. */
    public ?string $arbitrationNote = null;

    public static function group(): string
    {
        return 'parcel_tariff';
    }
}
