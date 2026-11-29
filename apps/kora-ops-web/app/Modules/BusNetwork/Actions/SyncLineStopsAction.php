<?php

namespace App\Modules\BusNetwork\Actions;

use App\Modules\BusNetwork\Data\StopStatus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\BusNetwork\Services\LineSalesGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SyncLineStopsAction
{
    public function __construct(private readonly LineSalesGuard $salesGuard) {}

    /**
     * Réconcilie les arrêts d'une ligne avec le parcours envoyé par le studio.
     *
     * @param  array<int, array{uuid?: string|null, name: string, city: string, country: string, stop_order: int, physical_stop_id: int, km_from_origin: float, latitude: float|null, longitude: float|null}>  $stops
     */
    public function execute(Line $line, array $stops): void
    {
        DB::transaction(function () use ($line, $stops): void {
            Line::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            if ($this->salesGuard->hasSoldSegments($line)) {
                throw ValidationException::withMessages([
                    'stops' => 'Ce parcours ne peut plus être modifié : des billets vendus ou des paiements en cours existent sur ses départs. Créez une nouvelle ligne pour changer les segments.',
                ]);
            }

            $existingStops = $line->stops()->where('status', '!=', StopStatus::Archived->value)->get()->keyBy('uuid');
            $frozenStopUuids = $line->departures()->whereNotNull('stop_times')->pluck('stop_times')
                ->flatMap(fn ($stopTimes): array => array_column(is_array($stopTimes) ? $stopTimes : (json_decode((string) $stopTimes, true) ?: []), 'stop_uuid'))
                ->unique()->all();
            $previousPhysicalIds = $existingStops->pluck('physical_stop_id')->filter()->unique()->all();
            $incomingUuids = collect($stops)->pluck('uuid')->filter()->all();

            // Décale les ordres existants : UNIQUE (line_id, stop_order) interdit les échanges directs
            Stop::query()
                ->where('line_id', $line->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', StopStatus::Archived->value)
                ->update(['stop_order' => DB::raw('stop_order + 1000')]);

            foreach ($stops as $index => $data) {
                $attributes = [
                    'name' => $data['name'],
                    'city' => $data['city'],
                    'country' => $data['country'],
                    'stop_order' => $index + 1,
                    'physical_stop_id' => $data['physical_stop_id'],
                    'km_from_origin' => $data['km_from_origin'],
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                ];

                $existing = ! empty($data['uuid']) ? $existingStops->get($data['uuid']) : null;

                if ($existing instanceof Stop) {

                    Stop::query()->whereKey($existing->id)->update($attributes);
                } else {
                    $line->stops()->create([...$attributes, 'uuid' => Str::uuid()->toString()]);
                }
            }

            $existingStops
                ->reject(fn (Stop $stop): bool => in_array($stop->uuid, $incomingUuids, true))
                ->each(function (Stop $stop) use ($frozenStopUuids): void {
                    if ($stop->originFares()->exists() || $stop->destinationFares()->exists()) {
                        throw ValidationException::withMessages([
                            'stops' => "L'arrêt « {$stop->name} » ne peut pas être retiré : des tarifs y sont rattachés.",
                        ]);
                    }

                    if (in_array($stop->uuid, $frozenStopUuids, true)) {
                        Stop::query()->whereKey($stop->id)->update(['status' => StopStatus::Archived->value, 'stop_order' => 100000 + $stop->id]);

                        return;
                    }

                    $stop->delete();
                });

            PhysicalStop::query()
                ->whereIn('id', $previousPhysicalIds)
                ->where('status', StopStatus::Active->value)
                ->whereDoesntHave('stops')
                ->update(['status' => StopStatus::Archived->value]);
        });
    }
}
