<?php

namespace App\Modules\BusNetwork\Services;

use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Line;
use Illuminate\Database\Eloquent\Builder;

/** Une ligne est « vendue » dès qu'un départ porte un billet émis ou un paiement en cours ; un hold seul ne compte pas. */
class LineSalesGuard
{
    public function hasSoldSegments(Line $line): bool
    {
        return ReservationSegment::query()
            ->whereHas('departure', fn (Builder $q) => $q->where('line_id', $line->id))
            ->whereHas('reservation', function (Builder $q): void {
                $q->whereHas('tickets')
                    ->orWhereHas('payments', fn (Builder $p) => $p->whereIn('status', ['pending', 'confirmed', 'refunded']));
            })
            ->exists();
    }
}
