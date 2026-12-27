<?php

namespace App\Modules\Parcels\Services;

use App\Modules\Booking\Data\ReservationSegmentStatus;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ParcelDepartureCapacity
{
    public const DEFAULT_AUTHORIZED_WEIGHT_GRAMS = 8_000_000;

    public function __construct(private readonly OperationsSettings $settings) {}

    /** @param Collection<int, Departure> $departures */
    public function loadPassengers(Collection $departures): void
    {
        $segments = $this->passengerSegments()
            ->whereIn('departure_id', $departures->pluck('id'))
            ->get()
            ->groupBy('departure_id');

        foreach ($departures as $departure) {
            $departure->setRelation('parcelCapacityPassengers', $segments->get($departure->id, collect()));
        }
    }

    /** @return Builder<ReservationSegment> */
    private function passengerSegments(): Builder
    {
        return ReservationSegment::query()
            ->whereIn('status', [ReservationSegmentStatus::Paid, ReservationSegmentStatus::Ticketed, ReservationSegmentStatus::Boarded])
            ->whereNull('released_at')
            ->with('reservation:id,baggage_allowance_grams');
    }

    /**
     * @return array{authorized_weight_grams: int, empty_weight_grams: int|null, expected_passengers: int, boarded_passengers: int, estimated_passengers: int,
     *     passenger_weight_grams: int, baggage_grams: int, crew_weight_grams: int, safety_margin_grams: int,
     *     estimated_loaded_weight_grams: int|null, estimated_maximum_grams: int|null}
     */
    public function estimate(Departure $departure, ?int $authorized, ?int $empty): array
    {
        $authorized ??= self::DEFAULT_AUTHORIZED_WEIGHT_GRAMS;
        $segments = $departure->relationLoaded('parcelCapacityPassengers')
            ? $departure->getRelation('parcelCapacityPassengers')
            : null;
        if (! $segments instanceof Collection) {
            $segments = $this->passengerSegments()->where('departure_id', $departure->id)->get();
        }
        $positions = $departure->tripStops()->values()->pluck('id')->flip();
        $weights = array_fill(0, max(1, $positions->count() - 1), ['passengers' => 0, 'baggage' => 0]);
        $unlocatedPassengers = 0;
        $unlocatedBaggage = 0;
        $passengerWeight = $this->settings->parcelCapacityPersonWeightGrams;

        foreach ($segments as $segment) {
            $baggage = (int) ($segment->reservation->baggage_allowance_grams
                ?? $this->settings->parcelPassengerBaggageAllowanceGrams);
            $from = $positions->get($segment->origin_stop_id);
            $to = $positions->get($segment->destination_stop_id);
            if ($from === null || $to === null || $from >= $to) {
                $unlocatedPassengers++;
                $unlocatedBaggage += $baggage;

                continue;
            }

            for ($index = $from; $index < $to; $index++) {
                $current = $weights[$index] ?? ['passengers' => 0, 'baggage' => 0];
                $weights[$index] = [
                    'passengers' => $current['passengers'] + 1,
                    'baggage' => $current['baggage'] + $baggage,
                ];
            }
        }

        $peak = collect($weights)->sortByDesc(fn (array $leg): int => $leg['passengers'] * $passengerWeight + $leg['baggage'])->first();
        $estimatedPassengers = $peak['passengers'] + $unlocatedPassengers;
        $passengerMass = $estimatedPassengers * $passengerWeight;
        $baggage = $peak['baggage'] + $unlocatedBaggage;
        $crewCount = count(array_unique(array_filter([$departure->driver_id, $departure->secondary_driver_id, $departure->conductor_id, $departure->mechanic_id])));
        $crew = max(2, $crewCount) * $passengerWeight;
        $margin = $this->settings->parcelCapacitySafetyMarginGrams;
        $loaded = $empty === null ? null : $empty + $passengerMass + $baggage + $crew + $margin;

        return [
            'authorized_weight_grams' => $authorized,
            'empty_weight_grams' => $empty,
            'expected_passengers' => $segments->count(),
            'boarded_passengers' => $segments->where('status', ReservationSegmentStatus::Boarded)->count(),
            'estimated_passengers' => $estimatedPassengers,
            'passenger_weight_grams' => $passengerMass,
            'baggage_grams' => $baggage,
            'crew_weight_grams' => $crew,
            'safety_margin_grams' => $margin,
            'estimated_loaded_weight_grams' => $loaded,
            'estimated_maximum_grams' => $loaded === null ? null : max(0, $authorized - $loaded),
        ];
    }

    /**
     * Capacité Colis habituelle du bus, utilisée tant que le départ n'a pas
     * la sienne : sans elle, chaque nouveau départ refuserait tous les colis.
     */
    public function busDefault(Departure $departure): ?int
    {
        $bus = $departure->bus;
        if ($bus === null) {
            return null;
        }

        // Certaines pages ne chargent que quelques colonnes du bus.
        return array_key_exists('default_parcel_capacity_grams', $bus->getAttributes())
            ? $bus->default_parcel_capacity_grams
            : Bus::query()->whereKey($bus->id)->value('default_parcel_capacity_grams');
    }

    /** @return 'departure'|'bus'|null */
    public function source(Departure $departure, ?ParcelSouteBudget $budget): ?string
    {
        if ($budget !== null && $budget->bus_id === $departure->bus_id) {
            return 'departure';
        }

        return $this->busDefault($departure) === null ? null : 'bus';
    }

    public function effectiveLimit(Departure $departure, ?ParcelSouteBudget $budget): ?int
    {
        if ($budget === null || $budget->bus_id !== $departure->bus_id) {
            return $this->busDefault($departure);
        }
        if ($budget->empty_weight_grams === null) {
            return $budget->capacity_grams;
        }

        $estimate = $this->estimate($departure, $budget->authorized_weight_grams, $budget->empty_weight_grams);

        return min($budget->capacity_grams, $estimate['estimated_maximum_grams']);
    }
}
