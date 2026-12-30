<?php

namespace App\Modules\Parcels\Actions;

use App\Models\User;
use App\Modules\Parcels\Models\ParcelHub;
use Illuminate\Support\Facades\DB;

/** Permanently deletes a deposit location that never served a parcel. */
class DeleteParcelHubAction
{
    public function execute(ParcelHub $hub, User $actor): void
    {
        DB::transaction(function () use ($hub, $actor): void {
            // The lock waits for any intake in progress on this location.
            $hub = ParcelHub::query()->with(['agency', 'koraPoint', 'stop'])->lockForUpdate()->findOrFail($hub->id);
            abort_if($hub->isReplaced(), 409, __('parcels.deposit_replaced'));
            abort_unless(ParcelHub::query()->deletable()->whereKey($hub->id)->exists(), 409, __('parcels.deposit_used_not_deletable'));

            activity('parcels')->performedOn($hub)->causedBy($actor)->withProperties([
                'uuid' => $hub->uuid,
                'name' => $hub->displayName(),
                'kind' => $hub->kind,
                'agency_uuid' => $hub->agency?->uuid,
                'kora_point_uuid' => $hub->koraPoint?->uuid,
                'stop_uuid' => $hub->stop?->uuid,
            ])->log('parcel_hub_deleted');

            $hub->delete();
        });
    }
}
