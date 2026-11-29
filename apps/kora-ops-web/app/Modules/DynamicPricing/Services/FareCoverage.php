<?php

namespace App\Modules\DynamicPricing\Services;

use App\Modules\BusNetwork\Data\StopStatus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\DynamicPricing\Actions\CalculateFarePreviewAction;
use App\Modules\DynamicPricing\Data\FareDirection;
use App\Modules\DynamicPricing\Data\FareStatus;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\DynamicPricing\Models\ServiceClass;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Collection;

final class FareCoverage
{
    public function __construct(private CalculateFarePreviewAction $preview) {}

    /** @return Generator<int, array{key: string, origin: string, destination: string, direction: string, serviceClass: ?string, status: string, amount: ?int, currency: ?string}> */
    public function segments(Line $line, CarbonInterface $date, ?string $city = null): Generator
    {
        $stops = $line->stops->where('status', StopStatus::Active)->values();
        $fares = $line->fares->filter(fn (Fare $fare): bool => $fare->status !== FareStatus::Archived);
        $classes = $fares->pluck('serviceClass')->filter()->unique('id')->sortBy('sort_order')->values()->all() ?: [null];
        $faresByPair = $fares->groupBy(fn (Fare $fare): string => $fare->origin_stop_id.':'.$fare->destination_stop_id);

        foreach ($stops as $index => $origin) {
            foreach ($stops->slice($index + 1) as $destination) {
                if ($city !== null && $origin->city !== $city && $destination->city !== $city) {
                    continue;
                }

                $pair = ($faresByPair->get($origin->id.':'.$destination->id) ?? new Collection)
                    ->merge($faresByPair->get($destination->id.':'.$origin->id) ?? new Collection);

                foreach ($classes as $class) {
                    yield $this->segment($pair, $origin, $destination, FareDirection::Outbound, $class, $date);

                    if ($line->bidirectional) {
                        yield $this->segment($pair, $destination, $origin, FareDirection::Return, $class, $date);
                    }
                }
            }
        }
    }

    /**
     * @param  Collection<int, Fare>  $fares
     * @return array{key: string, origin: string, destination: string, direction: string, serviceClass: ?string, status: string, amount: ?int, currency: ?string}
     */
    private function segment(Collection $fares, Stop $origin, Stop $destination, FareDirection $direction, ?ServiceClass $class, CarbonInterface $date): array
    {
        $reverseDirection = $direction === FareDirection::Outbound ? FareDirection::Return : FareDirection::Outbound;
        $matching = $fares->filter(fn (Fare $fare): bool => $fare->service_class_id === $class?->id
            && ($fare->origin_stop_id === $origin->id
                ? in_array($fare->direction, [$direction->value, FareDirection::Both->value], true)
                : in_array($fare->direction, [$reverseDirection->value, FareDirection::Both->value], true)));
        $active = $matching->filter(fn (Fare $fare): bool => $fare->status === FareStatus::Active);
        $price = $this->preview->handleFromLoadedFares($active, $origin, $destination, $date, $direction->value, $class);

        $status = match (true) {
            $price !== null => 'current',
            $active->contains(fn (Fare $fare): bool => $fare->effective_from?->toDateString() > $date->toDateString()) => 'future',
            $matching->contains(fn (Fare $fare): bool => $fare->status === FareStatus::Draft) => 'draft',
            $active->isNotEmpty() => 'expired',
            default => 'missing',
        };

        return [
            'key' => implode(':', [$origin->uuid, $destination->uuid, $direction->value, $class?->uuid]),
            'origin' => $origin->name,
            'destination' => $destination->name,
            'direction' => $direction->value,
            'serviceClass' => $class?->name,
            'status' => $status,
            'amount' => $price['base_amount'] ?? null,
            'currency' => $price['currency'] ?? null,
        ];
    }
}
