<?php

namespace App\Modules\Parcels\Data;

/**
 * Nature of one arbitrated figure of the tariff grid.
 *
 * The kind says what the figure is; the scope says where it applies (a distance
 * band, a goods category, or the domestic grid). Keeping every figure in one
 * table lets the administration screen edit the whole policy in one place.
 */
enum ParcelTariffRuleKind: string
{
    /** Base price for a weight band of the national grid. */
    case WeightTier = 'weight_tier';

    /** Surcharge on the declared value, per weight band. */
    case ValueSurcharge = 'value_surcharge';

    /** Multiplier applied to a cross-border band (A, B, C). */
    case ZoneMultiplier = 'zone_multiplier';

    /** Customs provision on the declared value, per goods category. */
    case CustomsProvision = 'customs_provision';

    /** Flat price of an out-of-gauge item, per distance band. */
    case OutOfGauge = 'out_of_gauge';

    public function label(): string
    {
        return match ($this) {
            self::WeightTier => __('parcels.tariff_rule_weight_tier'),
            self::ValueSurcharge => __('parcels.tariff_rule_value_surcharge'),
            self::ZoneMultiplier => __('parcels.tariff_rule_zone_multiplier'),
            self::CustomsProvision => __('parcels.tariff_rule_customs_provision'),
            self::OutOfGauge => __('parcels.tariff_rule_out_of_gauge'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }
}
