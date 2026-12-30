<?php

namespace App\Modules\Parcels\Actions;

use App\Modules\Parcels\Models\ParcelHub;

/**
 * Edits a current deposit location. Parcels keep pointing at the row they were
 * created with, so moving a used location to another stop opens a new row and
 * leaves the previous one untouched.
 */
class SaveParcelHubVersionAction
{
    /**
     * Must run inside a transaction, on a locked current row.
     *
     * @param  array<string, mixed>  $values
     */
    public function execute(ParcelHub $hub, int $stopId, array $values): ParcelHub
    {
        if ($hub->stop_id === $stopId || ! $hub->isUsed()) {
            $hub->update([...$values, 'stop_id' => $stopId]);

            return $hub;
        }

        $next = $hub->replicate(['uuid', 'replaced_at', 'replaced_by_id']);
        $next->fill([...$values, 'stop_id' => $stopId]);

        // The old row leaves the "current" unique indexes before the new one is inserted.
        $hub->forceFill(['replaced_at' => now()])->save();
        $next->save();

        ParcelHub::query()->where('id', $hub->id)->orWhere('replaced_by_id', $hub->id)
            ->update(['replaced_by_id' => $next->id]);

        return $next;
    }
}
