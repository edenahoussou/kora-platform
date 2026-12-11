<?php

namespace App\Modules\Parcels\Models;

use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $planned_departure_at
 * @property CarbonImmutable|null $planned_arrival_at
 */
class ParcelItineraryLeg extends KoraModel
{
    protected $fillable = [
        'itinerary_id', 'leg_order', 'departure_id', 'origin_stop_id', 'destination_stop_id',
        'planned_departure_at', 'planned_arrival_at', 'capacity_grams', 'reserved_grams',
        'available_grams', 'capacity_status',
    ];

    protected function casts(): array
    {
        return [
            'planned_departure_at' => 'immutable_datetime',
            'planned_arrival_at' => 'immutable_datetime',
            'capacity_grams' => 'integer',
            'reserved_grams' => 'integer',
            'available_grams' => 'integer',
        ];
    }

    /** @return BelongsTo<ParcelItinerary, $this> */
    public function itinerary(): BelongsTo
    {
        return $this->belongsTo(ParcelItinerary::class, 'itinerary_id');
    }

    /** @return BelongsTo<Departure, $this> */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(Departure::class);
    }

    /** @return BelongsTo<Stop, $this> */
    public function originStop(): BelongsTo
    {
        return $this->belongsTo(Stop::class, 'origin_stop_id');
    }

    /** @return BelongsTo<Stop, $this> */
    public function destinationStop(): BelongsTo
    {
        return $this->belongsTo(Stop::class, 'destination_stop_id');
    }

    /** @return HasMany<ParcelAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ParcelAssignment::class, 'itinerary_leg_id');
    }
}
