<?php

namespace App\Modules\Parcels\Models;

use App\Modules\Support\Models\KoraModel;

class ParcelOutOfGaugeItem extends KoraModel
{
    protected $fillable = [
        'code', 'label', 'family', 'handling_label', 'requires_registration_number',
        'requires_fuel_drained', 'sort_order', 'active', 'archived_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'requires_registration_number' => 'boolean',
            'requires_fuel_drained' => 'boolean',
            'archived_at' => 'immutable_datetime',
        ];
    }
}
