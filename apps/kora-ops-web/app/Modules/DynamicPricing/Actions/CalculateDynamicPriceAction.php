<?php

namespace App\Modules\DynamicPricing\Actions;

use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\DynamicPricing\Data\DynamicPriceResult;
use App\Modules\DynamicPricing\Data\FareStatus;
use App\Modules\DynamicPricing\Data\PricingRuleType;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\DynamicPricing\Models\PricingRule;
use App\Modules\DynamicPricing\Models\PricingSetting;
use App\Modules\DynamicPricing\Models\ServiceClass;
use App\Modules\DynamicPricing\Services\PricingSearchContext;
use App\Modules\SeatInventory\Actions\BuildSeatAvailabilityAction;
use App\Modules\SeatInventory\Data\SeatAvailabilityStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

class CalculateDynamicPriceAction
{
    public function __construct(
        private BuildSeatAvailabilityAction $buildSeatAvailability,
        private MatchPricingRuleAction $matchPricingRule,
    ) {}

    /** @param Collection<int, ReservationSegment>|null $occupyingSegments */
    public function handle(
        Departure $departure,
        Stop $originStop,
        Stop $destinationStop,
        ?ServiceClass $serviceClass = null,
        ?PricingSearchContext $search = null,
        ?Collection $occupyingSegments = null,
    ): ?DynamicPriceResult {
        $departure->loadMissing('line');

        if ($departure->line->one_off_route_key !== null) {
            $fare = Fare::punctual($departure, $originStop, $destinationStop, $serviceClass);

            return $fare === null ? null : new DynamicPriceResult(
                fare: $fare, rule: null, fillRate: 0.0, hoursBeforeDeparture: 0.0,
                coefficient: 1.0, baseAmount: (int) $fare->base_amount, finalAmount: (int) $fare->base_amount,
            );
        }

        $fare = $search !== null && $departure->line->relationLoaded('fares')
            ? $this->fareFromLoadedLine($departure, $originStop, $destinationStop, $serviceClass)
            : $this->queryFare($departure, $originStop, $destinationStop, $serviceClass);
        if ($fare === null) {
            return null;
        }

        [$fillRate, $hoursBeforeDeparture] = $this->measureConditionInputs($departure, $originStop, $destinationStop, $occupyingSegments);
        $rule = $this->matchPricingRule->handle($departure, $originStop, $destinationStop, $fillRate, $hoursBeforeDeparture, $search);
        $coefficient = $this->coefficientFor($rule);
        $settings = $search === null ? PricingSetting::current() : $search->settings();
        $coefficient = $this->applyFloorAndCeiling($coefficient, $settings);
        $baseAmount = (int) $fare->base_amount;

        return new DynamicPriceResult(
            fare: $fare,
            rule: $rule,
            fillRate: $fillRate,
            hoursBeforeDeparture: $hoursBeforeDeparture,
            coefficient: $coefficient,
            baseAmount: $baseAmount,
            finalAmount: (int) round($baseAmount * $coefficient),
        );
    }

    private function queryFare(Departure $departure, Stop $originStop, Stop $destinationStop, ?ServiceClass $serviceClass): ?Fare
    {
        $fareQuery = Fare::query()
            ->with('serviceClass')
            ->whereBelongsTo($departure->line)
            ->whereBelongsTo($originStop, 'originStop')
            ->whereBelongsTo($destinationStop, 'destinationStop')
            ->where('status', FareStatus::Active->value)
            ->whereDate('effective_from', '<=', $departure->departure_date)
            ->where(fn ($query) => $query
                ->whereNull('effective_until')
                ->orWhereDate('effective_until', '>=', $departure->departure_date));

        if ($serviceClass) {
            $fareQuery->where('service_class_id', $serviceClass->id);
        }

        return $fareQuery->orderByDesc('effective_from')->orderBy('id')->first();
    }

    private function fareFromLoadedLine(Departure $departure, Stop $originStop, Stop $destinationStop, ?ServiceClass $serviceClass): ?Fare
    {
        $date = $departure->departure_date?->toDateString();
        if ($date === null) {
            return null;
        }

        return $departure->line->fares
            ->filter(fn (Fare $fare): bool => $fare->origin_stop_id === $originStop->id
                && $fare->destination_stop_id === $destinationStop->id
                && ($serviceClass === null || $fare->service_class_id === $serviceClass->id)
                && $fare->status === FareStatus::Active
                && $fare->effective_from !== null && $fare->effective_from->toDateString() <= $date
                && ($fare->effective_until === null || $fare->effective_until->toDateString() >= $date))
            ->sortBy([['effective_from', 'desc'], ['id', 'asc']])
            ->first();
    }

    /**
     * @param  Collection<int, ReservationSegment>|null  $occupyingSegments
     * @return array{0: float, 1: float}
     */
    private function measureConditionInputs(Departure $departure, Stop $originStop, Stop $destinationStop, ?Collection $occupyingSegments): array
    {
        $seats = $this->buildSeatAvailability->handle($departure, $originStop, $destinationStop, $occupyingSegments);
        $sellableSeats = $seats->filter(fn ($seat) => $seat->availabilityStatus !== SeatAvailabilityStatus::Blocked);
        $sellableCount = $sellableSeats->count();

        $fillRate = $sellableCount > 0
            ? round($sellableSeats->whereIn('availabilityStatus', [SeatAvailabilityStatus::Held, SeatAvailabilityStatus::Occupied])->count() / $sellableCount * 100, 2)
            : 0.0;

        $scheduledAt = $departure->scheduledDepartureAt();
        $hoursBeforeDeparture = round(Carbon::now()->diffInHours($scheduledAt, true) * ($scheduledAt->isFuture() ? 1 : -1), 2);

        return [$fillRate, $hoursBeforeDeparture];
    }

    private function coefficientFor(?PricingRule $rule): float
    {
        if (! $rule) {
            return 1.0;
        }

        $percentage = (float) $rule->percentage;

        return $rule->type === PricingRuleType::Increase
            ? round(1.0 + ($percentage / 100), 4)
            : round(max(0.0, 1.0 - ($percentage / 100)), 4);
    }

    private function applyFloorAndCeiling(float $coefficient, ?PricingSetting $settings): float
    {
        if (! $settings) {
            return $coefficient;
        }

        if ($settings->floor_coefficient !== null) {
            $coefficient = max($coefficient, (float) $settings->floor_coefficient);
        }
        if ($settings->ceiling_coefficient !== null) {
            $coefficient = min($coefficient, (float) $settings->ceiling_coefficient);
        }

        return round($coefficient, 4);
    }
}
