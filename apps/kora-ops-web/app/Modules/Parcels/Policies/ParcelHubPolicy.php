<?php

namespace App\Modules\Parcels\Policies;

use App\Models\User;
use App\Modules\Parcels\Models\ParcelHub;
use App\Policies\Concerns\AuthorizesPermissions;

/**
 * Single place deciding who manages deposit locations. State conflicts
 * (archived, replaced, already used) are checked by the actions, under lock.
 */
class ParcelHubPolicy
{
    use AuthorizesPermissions;

    public function create(User $user): bool
    {
        return $this->configures($user);
    }

    public function update(User $user, ParcelHub $hub): bool
    {
        return $this->configures($user);
    }

    public function archive(User $user, ParcelHub $hub): bool
    {
        return $this->configures($user);
    }

    public function delete(User $user, ParcelHub $hub): bool
    {
        return $this->allows($user, 'parcels.network') && $this->allows($user, 'parcels.hubs.delete');
    }

    private function configures(User $user): bool
    {
        return $this->allows($user, 'parcels.network') && $this->allows($user, 'parcels.configure');
    }
}
