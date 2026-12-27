<?php

namespace App\Modules\Parcels\Models;

use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\Support\Models\KoraModel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable|null $transported_at
 * @property CarbonImmutable|null $loaded_at
 * @property CarbonImmutable|null $unloaded_at
 * @property CarbonImmutable|null $released_at
 */
class ParcelAssignment extends KoraModel
{
    protected $fillable = [
        'parcel_id', 'itinerary_leg_id', 'departure_id', 'bus_id', 'origin_stop_id', 'destination_stop_id',
        'return_leg', 'loaded_at', 'transported_at', 'unloaded_at', 'released_at',
    ];

    protected function casts(): array
    {
        return [
            'return_leg' => 'boolean',
            'loaded_at' => 'immutable_datetime',
            'transported_at' => 'immutable_datetime',
            'unloaded_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    /**
     * Arrivée au point de retrait du colis, et non au terminus de la ligne.
     * Une affectation sans itinéraire garde l'arrivée estimée du car.
     */
    public function expectedArrivalAt(): ?CarbonInterface
    {
        if ($this->unloaded_at !== null) {
            return $this->unloaded_at;
        }

        $planned = $this->itineraryLeg->planned_arrival_at ?? $this->departure?->estimated_arrival_at;

        return $planned?->copy()->addMinutes((int) ($this->departure->delay_minutes ?? 0));
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<Departure, $this> */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(Departure::class);
    }

    /** @return BelongsTo<ParcelItineraryLeg, $this> */
    public function itineraryLeg(): BelongsTo
    {
        return $this->belongsTo(ParcelItineraryLeg::class, 'itinerary_leg_id');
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
}
