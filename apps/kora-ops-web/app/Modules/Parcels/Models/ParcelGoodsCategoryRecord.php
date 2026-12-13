<?php

namespace App\Modules\Parcels\Models;

use App\Modules\Support\Models\KoraModel;

class ParcelGoodsCategoryRecord extends KoraModel
{
    protected $table = 'parcel_goods_categories';

    protected $fillable = ['code', 'label', 'active', 'archived_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'archived_at' => 'immutable_datetime',
        ];
    }
}
