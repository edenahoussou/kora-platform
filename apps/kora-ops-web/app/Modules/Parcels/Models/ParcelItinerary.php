<?php

namespace App\Modules\Parcels\Models;

use App\Models\User;
use App\Modules\Parcels\Data\ParcelItineraryStatus;
use App\Modules\Support\Models\KoraModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property ParcelItineraryStatus $status
 */
class ParcelItinerary extends KoraModel
{
    protected $fillable = ['parcel_id', 'revision', 'status', 'created_by', 'confirmed_by', 'confirmed_at'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'immutable_datetime', 'status' => ParcelItineraryStatus::class];
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** @return HasMany<ParcelItineraryLeg, $this> */
    public function legs(): HasMany
    {
        return $this->hasMany(ParcelItineraryLeg::class, 'itinerary_id')->orderBy('leg_order');
    }
}
