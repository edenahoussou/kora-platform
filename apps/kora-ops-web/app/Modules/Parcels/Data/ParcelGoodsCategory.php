<?php

namespace App\Modules\Parcels\Data;

/**
 * Declared nature of the goods inside a parcel.
 *
 * The category drives the customs provision on cross-border corridors once the
 * lead has arbitrated the rates; until then it is captured and stored only, and
 * no amount is derived from it.
 */
enum ParcelGoodsCategory: string
{
    case StapleFood = 'staple_food';
    case PersonalGoods = 'personal_goods';
    case ElectronicsValuables = 'electronics_valuables';

    public function label(): string
    {
        return match ($this) {
            self::StapleFood => __('parcels.goods_category_staple_food'),
            self::PersonalGoods => __('parcels.goods_category_personal_goods'),
            self::ElectronicsValuables => __('parcels.goods_category_electronics_valuables'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $category): string => $category->value, self::cases());
    }
}
