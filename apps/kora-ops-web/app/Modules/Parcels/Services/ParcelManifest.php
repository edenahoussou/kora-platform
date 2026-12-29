<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Services\CrewDepartureScope;
use App\Modules\Parcels\Exceptions\ParcelScanException;
use App\Modules\Parcels\Models\ParcelAssignment;
use Carbon\CarbonInterface;

/**
 * Builds the hold manifest for a real Bus departure.
 *
 * The manifest is intentionally public-reference only: it never exposes
 * parcel, assignment, agency or user identifiers. It is sorted by the
 * departure stop sequence so ground staff can load the hold stop by stop.
 */
class ParcelManifest
{
    public function authorize(User $user, Departure $departure, CrewDepartureScope $crew): void
    {
        $crewAllowed = $crew->query($user, 'parcels.scan')->whereKey($departure->id)->exists();
        $agencyAllowed = $user->can('parcels.manifest')
            && ($user->can('parcels.network') || $this->servesUserAgency($user, $departure));

        if (! $crewAllowed && ! $agencyAllowed) {
            throw new ParcelScanException(ParcelScanException::DEPARTURE_NOT_ASSIGNED);
        }
    }

    private function servesUserAgency(User $user, Departure $departure): bool
    {
        if ($user->agency_id === null) {
            return false;
        }

        return ParcelAssignment::query()
            ->where('departure_id', $departure->id)
            ->whereNull('released_at')
            ->where(function ($query) use ($user): void {
                $query->whereHas('parcel.depositHub', fn ($hub) => $hub->where('agency_id', $user->agency_id))
                    ->orWhereHas('parcel.destinationHub', fn ($hub) => $hub->where('agency_id', $user->agency_id));
            })
            ->exists();
    }

    /** @return array<string, mixed> */
    public function build(Departure $departure): array
    {
        $departure->loadMissing(['line.stops', 'bus']);
        $stops = $departure->tripStops()->values();
        $order = $stops->pluck('id')->flip();

        $rows = ParcelAssignment::query()
            ->where('departure_id', $departure->id)
            ->where('bus_id', $departure->bus_id)
            ->whereNull('released_at')
            ->with(['parcel.depositHub.stop', 'parcel.destinationHub.stop', 'originStop', 'destinationStop'])
            ->get()
            ->map(function (ParcelAssignment $assignment) use ($order): array {
                $parcel = $assignment->parcel;
                $origin = $assignment->return_leg ? $parcel?->destinationHub?->stop : $parcel?->depositHub?->stop;
                $destination = $assignment->return_leg ? $parcel?->depositHub?->stop : $parcel?->destinationHub?->stop;
                // Tronçon de CE départ : en correspondance, il diffère du trajet
                // complet du colis (origin_stop / destination_stop).
                $loadStop = $assignment->originStop;
                $unloadStop = $assignment->destinationStop;
                $trackingUrl = $parcel?->reference
                    ? route('api.v1.parcels.tracking', ['reference' => $parcel->reference])
                    : null;

                return [
                    'reference' => $parcel?->reference,
                    'weight_grams' => $parcel?->weight_grams,
                    'status' => $parcel?->status,
                    'origin_stop_uuid' => $origin?->uuid,
                    'origin_stop' => $origin?->name,
                    'destination_stop_uuid' => $destination?->uuid,
                    'destination_stop' => $destination?->name,
                    'load_stop_uuid' => $loadStop?->uuid,
                    'load_stop' => $loadStop?->name,
                    'unload_stop_uuid' => $unloadStop?->uuid,
                    'unload_stop' => $unloadStop?->name,
                    'loaded_at' => $assignment->loaded_at?->toIso8601String(),
                    'unloaded_at' => $assignment->unloaded_at?->toIso8601String(),
                    'qr_payload' => $trackingUrl,
                    'origin_order' => $loadStop === null ? PHP_INT_MAX : (int) ($order[$loadStop->id] ?? PHP_INT_MAX),
                    'destination_order' => $unloadStop === null ? PHP_INT_MAX : (int) ($order[$unloadStop->id] ?? PHP_INT_MAX),
                ];
            })
            ->sortBy(fn (array $row): array => [$row['origin_order'], $row['destination_order'], (string) $row['reference']])
            ->values()
            ->map(function (array $row, int $index): array {
                unset($row['origin_order'], $row['destination_order']);

                return ['sequence' => $index + 1] + $row;
            });

        $first = $stops->first();
        $last = $stops->last();
        $payload = [
            'departure' => [
                'uuid' => $departure->uuid,
                'line_code' => $departure->line?->code,
                'line_name' => $departure->line?->name,
                'bus_registration' => $departure->bus?->registration_number,
                'departure_date' => $departure->departure_date instanceof CarbonInterface
                    ? $departure->departure_date->toDateString()
                    : (string) $departure->departure_date,
                'departure_time' => substr((string) $departure->departure_time, 0, 5),
                'status' => $departure->status->value,
                'origin_stop' => $first?->name,
                'destination_stop' => $last?->name,
            ],
            'stops' => $stops->values()->map(fn (Stop $stop, int $index): array => [
                'sequence' => $index + 1,
                'uuid' => $stop->uuid,
                'name' => $stop->name,
                'city' => $stop->city,
            ])->all(),
            'summary' => [
                'parcels' => $rows->count(),
                'weight_grams' => (int) $rows->sum('weight_grams'),
                'loaded' => $rows->whereNotNull('loaded_at')->count(),
                'unloaded' => $rows->whereNotNull('unloaded_at')->count(),
            ],
            'parcels' => $rows->all(),
        ];
        $version = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return $payload + [
            'version' => $version,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
