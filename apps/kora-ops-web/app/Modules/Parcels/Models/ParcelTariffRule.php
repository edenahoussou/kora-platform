<?php

namespace App\Modules\Parcels\Models;

use App\Modules\Parcels\Data\ParcelTariffRuleKind;
use App\Modules\Support\Models\KoraModel;

/**
 * One arbitrated figure of the tariff grid.
 *
 * @property ParcelTariffRuleKind $kind
 *
 * A row never carries a guessed amount: an unarbitrated decision simply has no
 * row, which is what the policy reports as pending.
 */
class ParcelTariffRule extends KoraModel
{
    protected $fillable = [
        'tariff_version_id', 'kind', 'scope', 'item_code', 'from_grams', 'to_grams',
        'from_value_fcfa', 'to_value_fcfa', 'amount_fcfa', 'basis_points',
        'minimum_basis_points', 'maximum_basis_points', 'multiplier', 'active', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ParcelTariffRuleKind::class,
            'from_grams' => 'integer',
            'to_grams' => 'integer',
            'from_value_fcfa' => 'integer',
            'to_value_fcfa' => 'integer',
            'amount_fcfa' => 'integer',
            'basis_points' => 'integer',
            'minimum_basis_points' => 'integer',
            'maximum_basis_points' => 'integer',
            'multiplier' => 'float',
            'active' => 'boolean',
        ];
    }
}
