<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Parcels\Models\ParcelHub;
use Ramsey\Uuid\Uuid;

final readonly class LegacyParcelCorridors
{
    public function __construct(private ParcelRouting $routing) {}

    public static function identifier(string $origin, string $destination): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'kora:parcels:'.strtolower($origin.':'.$destination))->toString();
    }

    /** @return array{deposit_hub_uuid: string, destination_hub_uuid: string}|null */
    public function resolve(string $uuid): ?array
    {
        foreach ($this->available() as $id => $route) {
            if ($id === strtolower($uuid)) {
                return [
                    'deposit_hub_uuid' => $route['origin']->uuid,
                    'destination_hub_uuid' => $route['destination']->uuid,
                ];
            }
        }

        return null;
    }

    /** @return \Generator<string, array{origin: ParcelHub, destination: ParcelHub}> */
    public function available(): \Generator
    {
        $hubs = ParcelHub::query()->active()->with(['stop', 'koraPoint'])->get();
        foreach ($this->routing->activeRoutes($hubs) as $route) {
            $origin = $route['origin'];
            $destination = $route['destination'];
            yield self::identifier($origin->uuid, $destination->uuid) => compact('origin', 'destination');
        }
    }
}
