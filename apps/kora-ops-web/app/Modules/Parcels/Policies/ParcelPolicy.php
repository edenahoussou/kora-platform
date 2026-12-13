<?php

namespace App\Modules\Parcels\Policies;

use App\Models\User;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Services\ParcelAccess;

class ParcelPolicy
{
    public function __construct(private readonly ParcelAccess $access) {}

    /**
     * Tells whether the actor may resume the parcel at the deposit counter.
     */
    public function resumeAtCounter(User $user, Parcel $parcel): bool
    {
        return $this->access->canResumeAtCounter($user, $parcel);
    }
}
