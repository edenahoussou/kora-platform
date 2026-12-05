<?php

namespace Database\Factories\Modules\Departures;

use App\Modules\BusNetwork\Models\PhysicalStop;
use App\Modules\Departures\Models\OneOffDeparture;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<OneOffDeparture> */
class OneOffDepartureFactory extends Factory
{
    protected $model = OneOffDeparture::class;

    public function definition(): array
    {
        $points = array_map(fn (string $city): string => PhysicalStop::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => fake()->unique()->streetName(),
            'city' => $city,
            'country' => 'BJ',
            'status' => 'active',
        ])->uuid, ['Cotonou', 'Bohicon']);

        return [
            'uuid' => (string) Str::uuid(),
            'service_date' => today()->addDay()->toDateString(),
            'payload' => ['stop_uuids' => $points, 'time' => '09:00', 'timezone' => 'Africa/Porto-Novo', 'duration' => null, 'bus_uuid' => null, 'crew' => [], 'prices' => []],
        ];
    }
}
