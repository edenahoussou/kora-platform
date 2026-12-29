<?php

namespace App\Modules\Parcels\Services;

use App\Models\User;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Services\CrewDepartureScope;
use App\Modules\IdentityAccess\Data\TerminalP501Status;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Parcels\Data\ParcelEventKind;
use App\Modules\Parcels\Data\ParcelItineraryStatus;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Exceptions\ParcelScanException;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelAssignment;
use App\Modules\Parcels\Models\ParcelEvent;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelSouteBudget;
use App\Modules\Payments\Data\PaymentStatus;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ParcelTransport
{
    public function __construct(
        private ParcelAccess $access,
        private CrewDepartureScope $crew,
        private ParcelNotifications $notifications,
        private ParcelRouting $routing,
        private ParcelDepartureCapacity $departureCapacity,
    ) {}

    public function ready(Parcel $parcel, User $actor): Parcel
    {
        return DB::transaction(function () use ($parcel, $actor): Parcel {
            $parcel = $this->lock($parcel);
            $hub = $parcel->depositHub;
            $this->access->atHub($actor, $hub, 'parcels.intake');
            abort_unless($parcel->status === ParcelStatus::Registered, 409);
            abort_unless($this->settledCharge($parcel, false), 409, __('parcels.deposit_charge_unsettled_ready'));
            $parcel->update(['status' => ParcelStatus::Ready]);
            $parcel->record('ready', $actor, $hub);
            $this->notifications->milestone($parcel, 'ready');

            return $parcel;
        });
    }

    public function capacity(Departure $departure, int $grams, int $authorized, int $empty): ParcelSouteBudget
    {
        return DB::transaction(function () use ($departure, $grams, $authorized, $empty): ParcelSouteBudget {
            $departure = Departure::query()->lockForUpdate()->findOrFail($departure->id);
            abort_unless(in_array($departure->status, [DepartureStatus::Scheduled, DepartureStatus::Boarding], true), 409, 'Ce départ ne peut plus être modifié.');
            abort_if($this->reservedGrams($departure) > $grams, 409, __('parcels.capacity_below_reserved'));

            $budget = ParcelSouteBudget::query()->firstOrNew(['departure_id' => $departure->id]);
            $estimate = $this->departureCapacity->estimate($departure, $authorized, $empty);
            if ($grams > $estimate['estimated_maximum_grams']) {
                $maximum = number_format($estimate['estimated_maximum_grams'], 0, ',', ' ');
                throw ValidationException::withMessages([
                    'capacity_grams' => "La capacité Colis ne peut pas dépasser le maximum estimé de {$maximum} g.",
                ]);
            }

            $budget->fill([
                'bus_id' => $departure->bus_id,
                'capacity_grams' => $grams,
                'authorized_weight_grams' => $authorized,
                'empty_weight_grams' => $empty,
            ])->save();

            return $budget;
        });
    }

    /**
     * Résumé lisible de la soute d'un départ, pour la fiche départ OPS :
     * capacité du départ, sinon capacité par défaut du bus (null sans aucune des deux), grammes
     * déjà réservés par des colis affectés et reste disponible.
     *
     * @return array{capacity_grams: int|null, capacity_source: string|null, reserved_grams: int, remaining_grams: int|null}
     */
    public function souteSummary(Departure $departure): array
    {
        $budget = ParcelSouteBudget::query()->where('departure_id', $departure->id)->first();
        $capacity = $this->departureCapacity->effectiveLimit($departure, $budget);
        $reserved = $this->reservedGrams($departure);

        return [
            'capacity_grams' => $capacity === null ? null : (int) $capacity,
            'capacity_source' => $this->departureCapacity->source($departure, $budget),
            'reserved_grams' => $reserved,
            'remaining_grams' => $capacity === null ? null : max(0, (int) $capacity - $reserved),
        ];
    }

    /**
     * Build the server-derived assignment options for a paid parcel.
     *
     * @return array<string, mixed>
     */
    public function assignmentOptions(Parcel $parcel, User $actor): array
    {
        $this->access->require($actor, 'parcels.assign');

        $parcel = Parcel::query()->with(['depositHub.stop', 'destinationHub.stop', 'charges.settledPayment', 'assignments'])->findOrFail($parcel->id);
        $this->ensureUnblocked($parcel);
        abort_unless(in_array($parcel->status, [ParcelStatus::Ready, ParcelStatus::Assigned, ParcelStatus::ReturnPending], true), 409, __('parcels.parcel_not_ready'));
        $return = $parcel->status === ParcelStatus::ReturnPending;
        abort_if(! $return && ! $this->settledCharge($parcel, false), 409, __('parcels.parcel_charge_unsettled_assignment'));
        [$origin, $destination] = $this->hubs($parcel, $return);
        abort_if($origin->stop === null || $destination->stop === null, 409, __('parcels.parcel_route_incomplete'));

        $currentPlan = $parcel->itineraries()->where('status', ParcelItineraryStatus::Confirmed)->with('legs.departure')->first();
        $candidates = $this->routing->search($origin, $destination, (int) $parcel->weight_grams);
        $rows = $candidates->map(fn (array $candidate): array => [
            'itinerary_uuid' => $candidate['uuid'],
            'departure_uuids' => array_map(fn (array $leg): string => $leg['departure']->uuid, $candidate['legs']),
            'departure_at' => $candidate['departure_at']->toIso8601String(),
            'arrival_at' => $candidate['arrival_at']?->toIso8601String(),
            'connections_count' => $candidate['connections_count'],
            'transfer_wait_minutes' => $candidate['transfer_wait_minutes'],
            'capacity_status' => $candidate['capacity_status'],
            'eligible' => $candidate['assignable'],
            'legs' => array_map(fn (array $leg): array => [
                'departure_uuid' => $leg['departure']->uuid,
                'line_code' => $leg['departure']->line?->code,
                'line_name' => $leg['departure']->line?->name,
                'bus_registration' => $leg['departure']->bus?->registration_number,
                'origin_stop' => ['name' => $leg['origin_stop']->name, 'city' => $leg['origin_stop']->city],
                'destination_stop' => ['name' => $leg['destination_stop']->name, 'city' => $leg['destination_stop']->city],
                'departure_at' => $leg['departure_at']->toIso8601String(),
                'arrival_at' => $leg['arrival_at']?->toIso8601String(),
                'capacity_grams' => $leg['capacity_grams'],
                'reserved_grams' => $leg['reserved_grams'],
                'available_grams' => $leg['available_grams'],
                'capacity_status' => $leg['capacity_status'],
            ], $candidate['legs']),
        ])->values();

        return [
            'parcel_uuid' => $parcel->uuid,
            'status' => $parcel->status->value,
            'return_leg' => $return,
            'required_grams' => $parcel->weight_grams,
            'current_itinerary_uuid' => $currentPlan?->uuid,
            'itineraries' => $rows->all(),
        ];
    }

    /** @param list<string> $departureUuids */
    public function assign(Parcel $parcel, array $departureUuids, User $actor): Parcel
    {
        $this->access->require($actor, 'parcels.assign');

        return $this->assignTo($parcel, $departureUuids, $actor);
    }

    /**
     * Affecte le colis au départ choisi pendant la vente au guichet.
     *
     * L'agent n'a pas la permission `parcels.assign` (réaffectation depuis le
     * registre) : il peut seulement affecter un colis encore « prêt » de sa
     * propre agence, dans la même opération que l'encaissement.
     *
     * @param  list<string>  $departureUuids
     */
    public function assignAtCounter(Parcel $parcel, array $departureUuids, User $actor): Parcel
    {
        $this->access->atHub($actor, $parcel->depositHub, 'parcels.intake');
        abort_unless($parcel->status === ParcelStatus::Ready, 409, __('parcels.parcel_not_ready'));

        return $this->assignTo($parcel, $departureUuids, $actor);
    }

    /** @param list<string> $departureUuids */
    private function assignTo(Parcel $parcel, array $departureUuids, User $actor): Parcel
    {
        return DB::transaction(function () use ($parcel, $departureUuids, $actor): Parcel {
            $parcel = $this->lock($parcel);
            abort_unless(in_array($parcel->status, [ParcelStatus::Ready, ParcelStatus::Assigned, ParcelStatus::ReturnPending], true), 409);
            $return = $parcel->status === ParcelStatus::ReturnPending;
            [$origin, $destination] = $this->hubs($parcel, $return);
            abort_if(! $return && ! $this->settledCharge($parcel, false), 409, __('parcels.parcel_charge_unsettled_assignment'));
            $oldAssignments = $parcel->assignments()->whereNull('released_at')->get();
            abort_if($oldAssignments->contains(fn (ParcelAssignment $assignment): bool => $assignment->loaded_at !== null), 409, __('parcels.parcel_unload_before_reassign'));
            $departuresToLock = Departure::query()->whereIn('id', $oldAssignments->pluck('departure_id'))
                ->pluck('uuid')->merge($departureUuids)->unique()->values();
            $lockedDepartures = Departure::query()->whereIn('uuid', $departuresToLock)->orderBy('id')->lockForUpdate()->get();
            abort_unless($lockedDepartures->whereIn('uuid', $departureUuids)->count() === count(array_unique($departureUuids)), 409, __('parcels.no_departure_in_horizon'));

            foreach ($oldAssignments as $old) {
                $old->update(['released_at' => now()]);
                $parcel->record('assignment_released', $actor, assignment: $old);
            }

            $candidate = $this->routing->search($origin, $destination, (int) $parcel->weight_grams)
                ->first(fn (array $item): bool => array_map(fn (array $leg): string => $leg['departure']->uuid, $item['legs']) === $departureUuids);
            abort_unless($candidate !== null && $candidate['assignable'], 409, __('parcels.hold_capacity_insufficient'));

            $parcel->itineraries()->where('status', ParcelItineraryStatus::Confirmed)->update(['status' => ParcelItineraryStatus::Superseded]);
            $plan = $this->routing->recordProposal($parcel, $origin, $destination, (int) $parcel->weight_grams, $actor, $departureUuids);
            $plan->update(['status' => ParcelItineraryStatus::Confirmed, 'confirmed_by' => $actor->id, 'confirmed_at' => now()]);
            foreach ($candidate['legs'] as $index => $leg) {
                $planLeg = $plan->legs->get($index);
                $assignment = $parcel->assignments()->create([
                    'itinerary_leg_id' => $planLeg->id,
                    'departure_id' => $leg['departure']->id,
                    'bus_id' => $leg['departure']->bus_id,
                    'origin_stop_id' => $leg['origin_stop']->id,
                    'destination_stop_id' => $leg['destination_stop']->id,
                    'return_leg' => $return,
                ]);
                $parcel->record('assigned', $actor, assignment: $assignment, physicalStop: $leg['origin_stop']->physicalStop);
            }
            $parcel->update(['status' => ParcelStatus::Assigned]);

            return $parcel->refresh()->load([
                'assignments.departure.line',
                'assignments.originStop',
                'assignments.destinationStop',
                'assignments.itineraryLeg',
                'itineraries.legs.departure.line',
                'itineraries.legs.originStop',
                'itineraries.legs.destinationStop',
            ]);
        }, attempts: 3);
    }

    public function scan(
        Departure $departure,
        User $actor,
        TerminalP501 $terminal,
        string $reference,
        string $stopUuid,
        bool $loading,
        CarbonInterface $observedAt,
        string $operationUuid,
    ): Parcel {
        // Instant de référence : fuseau de stockage (celui de PHP, pas
        // app.timezone qui sert à l'affichage) et précision à la seconde, comme
        // en base. Sinon un rejeu légitime (millisecondes, décalage +01:00)
        // passe pour une autre opération et l'heure enregistrée est fausse.
        $observedAt = $observedAt->toImmutable()->setTimezone(date_default_timezone_get())->startOfSecond();

        return DB::transaction(function () use ($departure, $actor, $terminal, $reference, $stopUuid, $loading, $observedAt, $operationUuid): Parcel {
            $departure = Departure::query()->lockForUpdate()->findOrFail($departure->id);
            abort_unless(TerminalP501::query()->whereKey($terminal->id)->where('status', TerminalP501Status::Active)->exists(), 403);
            $this->ensureScan($this->crew->query($actor, 'parcels.scan')->whereKey($departure->id)->exists(), ParcelScanException::DEPARTURE_NOT_ASSIGNED);
            $parcel = Parcel::query()->where('reference', $reference)->lockForUpdate()->first()
                ?? throw new ParcelScanException(ParcelScanException::PARCEL_UNKNOWN);
            $kind = $loading ? 'loaded' : 'unloaded';
            $recorded = ParcelEvent::query()->where('operation_uuid', $operationUuid)->with(['assignment'])->first();
            if ($recorded !== null) {
                $this->ensureScan($recorded->parcel_id === $parcel->id && $recorded->kind === $kind
                    && $recorded->actor_id === $actor->id && $recorded->terminal_id === $terminal->id
                    && $recorded->assignment?->departure_id === $departure->id
                    && $recorded->observed_at->eq($observedAt)
                    && Stop::query()->where('uuid', $stopUuid)->where('physical_stop_id', $recorded->physical_stop_id)->exists(), ParcelScanException::OPERATION_UUID_REUSED);

                return $parcel;
            }
            $assignment = $parcel->assignments()->where('departure_id', $departure->id)->whereNull('released_at')->with('itineraryLeg.itinerary.legs')->latest('id')->first();
            if ($assignment === null || $assignment->bus_id !== $departure->bus_id) {
                throw new ParcelScanException(ParcelScanException::PARCEL_NOT_ASSIGNED);
            }
            $originStop = $assignment->originStop()->with('physicalStop')->firstOrFail();
            $destinationStop = $assignment->destinationStop()->with('physicalStop')->firstOrFail();
            $physicalStop = Stop::query()->where('uuid', $stopUuid)->with('physicalStop')->first()?->physicalStop;
            if ($physicalStop === null || $physicalStop->id !== ($loading ? $originStop : $destinationStop)->physical_stop_id) {
                throw new ParcelScanException(ParcelScanException::WRONG_STOP);
            }
            [$origin, $destination] = $this->hubs($parcel, $assignment->return_leg);
            $itineraryLeg = $assignment->itineraryLeg;
            $legCount = $itineraryLeg?->itinerary?->legs?->count() ?? 1;
            $isFirstLeg = $itineraryLeg === null || $itineraryLeg->leg_order === 1;
            $isFinalLeg = $itineraryLeg === null || $itineraryLeg->leg_order === $legCount;
            $hub = $loading && $isFirstLeg ? $origin : (! $loading && $isFinalLeg ? $destination : null);

            $this->ensureScan(! $this->hasBlockingIncident($parcel), ParcelScanException::PARCEL_BLOCKED);
            $this->ensureScan(! $observedAt->isFuture() && $observedAt->gte($assignment->created_at->copy()->startOfSecond()), ParcelScanException::SCAN_OUTSIDE_WINDOW);
            if ($loading) {
                $this->ensureScan($assignment->loaded_at === null, ParcelScanException::PARCEL_ALREADY_LOADED);
                if ($itineraryLeg !== null && $itineraryLeg->leg_order > 1) {
                    $previousLeg = $itineraryLeg->itinerary?->legs?->firstWhere('leg_order', $itineraryLeg->leg_order - 1);
                    $previousAssignment = $previousLeg?->assignments()->whereNull('released_at')->latest('id')->first();
                    $this->ensureScan($previousAssignment?->unloaded_at !== null
                        && $previousLeg->destinationStop->physical_stop_id === $physicalStop->id, ParcelScanException::PREVIOUS_LEG_NOT_UNLOADED);
                }
                $this->ensureScan(in_array($parcel->status, [ParcelStatus::Ready, ParcelStatus::Assigned, ParcelStatus::ReturnPending, ParcelStatus::InTransit], true), ParcelScanException::PARCEL_NOT_LOADABLE);
                $this->ensureScan($departure->departed_at === null || $observedAt->lte($departure->departed_at), ParcelScanException::DEPARTURE_ALREADY_DEPARTED);
                $budget = ParcelSouteBudget::query()->where('departure_id', $departure->id)->first();
                $limit = $this->departureCapacity->effectiveLimit($departure, $budget);
                $this->ensureScan($limit !== null && $this->reservedGrams($departure) <= $limit, ParcelScanException::HOLD_CAPACITY_INSUFFICIENT);
                $assignment->update(['loaded_at' => $observedAt]);
                $parcel->update(['custody_hub_id' => null, 'custody_physical_stop_id' => null, 'status' => ParcelStatus::Loaded]);
            } else {
                if ($assignment->loaded_at === null) {
                    throw new ParcelScanException(ParcelScanException::PARCEL_NOT_LOADED);
                }
                $this->ensureScan($assignment->unloaded_at === null, ParcelScanException::PARCEL_ALREADY_UNLOADED);
                if ($departure->departed_at === null) {
                    throw new ParcelScanException(ParcelScanException::DEPARTURE_NOT_DEPARTED);
                }
                $this->ensureScan($observedAt->gte($departure->departed_at) && $observedAt->gte($assignment->loaded_at), ParcelScanException::UNLOAD_BEFORE_DEPARTURE);
                $assignment->update(['unloaded_at' => $observedAt]);
                $parcel->update([
                    'custody_hub_id' => $isFinalLeg ? $destination->id : null,
                    'custody_physical_stop_id' => $isFinalLeg ? null : $physicalStop->id,
                    'status' => $isFinalLeg ? ($assignment->return_leg ? ParcelStatus::ReturnArrived : ParcelStatus::Arrived) : ParcelStatus::InTransit,
                ]);
                if ($isFinalLeg && ! $assignment->return_leg) {
                    $this->notifications->milestone($parcel, 'arrived');
                }
            }
            $parcel->record($kind, $actor, $hub, $assignment, $terminal, $observedAt, ['operation_uuid' => $operationUuid], physicalStop: $physicalStop);
            if ($loading && $departure->departed_at !== null) {
                $this->markTransit($parcel, $assignment, $departure->departed_at);
            }

            return $parcel;
        });
    }

    public function departureChanged(Departure $departure): void
    {
        if ($departure->status !== DepartureStatus::Cancelled && $departure->departed_at === null) {
            return;
        }

        ParcelAssignment::query()->where('departure_id', $departure->id)->whereNull('released_at')
            ->whereNull('unloaded_at')->with(['parcel', 'itineraryLeg.itinerary'])->eachById(function (ParcelAssignment $assignment) use ($departure): void {
                $parcel = Parcel::query()->lockForUpdate()->findOrFail($assignment->parcel_id);
                if ($departure->status === DepartureStatus::Cancelled) {
                    $this->invalidateUnloadedRoute($parcel, $assignment, 'departure_cancelled');
                } elseif ($assignment->loaded_at !== null && $departure->departed_at !== null) {
                    $this->markTransit($parcel, $assignment, $departure->departed_at);
                }
            });
    }

    public function releaseChangedDeparture(Departure $departure): void
    {
        ParcelAssignment::query()->where('departure_id', $departure->id)->whereNull('released_at')->whereNull('loaded_at')
            ->with(['parcel', 'itineraryLeg.itinerary'])->eachById(function (ParcelAssignment $assignment): void {
                $parcel = Parcel::query()->lockForUpdate()->findOrFail($assignment->parcel_id);
                $this->invalidateUnloadedRoute($parcel, $assignment, 'departure_changed');
            });
    }

    private function invalidateUnloadedRoute(Parcel $parcel, ParcelAssignment $assignment, string $event): void
    {
        $itinerary = $assignment->itineraryLeg?->itinerary;
        $activeAssignments = $itinerary === null
            ? collect([$assignment])
            : ParcelAssignment::query()->whereHas('itineraryLeg', fn ($query) => $query->where('itinerary_id', $itinerary->id))
                ->whereNull('released_at')->whereNull('unloaded_at')->lockForUpdate()->get();

        $hasAnyLoadedLeg = $itinerary !== null
            ? $itinerary->legs()->whereHas('assignments', fn ($query) => $query->whereNotNull('loaded_at'))->exists()
            : $activeAssignments->contains(fn (ParcelAssignment $active): bool => $active->loaded_at !== null);

        if ($hasAnyLoadedLeg) {
            $disruptionKey = hash('sha256', $event.':'.$assignment->departure_id);
            if (! $parcel->incidents()->where('idempotency_key', $disruptionKey)->exists()
                && ! $parcel->incidents()->where('kind', 'custody_discrepancy')->whereNull('resolved_at')->exists()) {
                $parcel->incidents()->create([
                    'kind' => 'custody_discrepancy',
                    'description' => 'Un départ de l’itinéraire confirmé a changé après le premier chargement. Une décision d’exploitation est requise avant la suite du transport.',
                    'blocking' => true,
                    'idempotency_key' => $disruptionKey,
                ]);
            }
            $itinerary?->update(['status' => ParcelItineraryStatus::NeedsReplan]);
            $parcel->record('loaded_departure_cancelled', assignment: $assignment, channel: 'system');

            return;
        }

        foreach ($activeAssignments as $active) {
            $active->update(['released_at' => now()]);
        }
        $itinerary?->update(['status' => ParcelItineraryStatus::NeedsReplan]);
        $parcel->update(['status' => $assignment->return_leg ? ParcelStatus::ReturnPending : ParcelStatus::Ready]);
        $parcel->record($event, assignment: $assignment, channel: 'system');
    }

    public function unloadAtOrigin(Parcel $parcel, User $actor, string $reason): Parcel
    {
        $this->access->require($actor, 'parcels.override');

        return DB::transaction(function () use ($parcel, $actor, $reason): Parcel {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            $assignment = $parcel->assignments()->whereNull('released_at')->whereNotNull('loaded_at')->whereNull('unloaded_at')->latest('id')->firstOrFail();
            [$origin] = $this->hubs($parcel, $assignment->return_leg);
            $this->access->atHub($actor, $origin, 'parcels.override');
            abort_unless($assignment->departure?->departed_at === null, 409);
            $assignment->update(['unloaded_at' => now(), 'released_at' => now()]);
            $parcel->update([
                'custody_hub_id' => $origin->id,
                'status' => $assignment->return_leg ? ParcelStatus::ReturnPending : ParcelStatus::Ready,
            ]);
            $parcel->record('unloaded_at_origin', $actor, $origin, $assignment, details: ['reason' => $reason]);

            return $parcel;
        });
    }

    public function lock(Parcel $parcel): Parcel
    {
        $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
        $this->ensureUnblocked($parcel);

        return $parcel;
    }

    private function ensureUnblocked(Parcel $parcel): void
    {
        abort_if($this->hasBlockingIncident($parcel), 409, __('parcels.parcel_blocked_by_incident'));
    }

    private function hasBlockingIncident(Parcel $parcel): bool
    {
        return $parcel->incidents()->where('blocking', true)->whereNull('resolved_at')->exists();
    }

    private function ensureScan(bool $allowed, string $errorCode): void
    {
        if (! $allowed) {
            throw new ParcelScanException($errorCode);
        }
    }

    /** @return array{ParcelHub, ParcelHub} */
    private function hubs(Parcel $parcel, bool $return): array
    {
        return $return
            ? [$parcel->destinationHub, $parcel->depositHub]
            : [$parcel->depositHub, $parcel->destinationHub];
    }

    private function reservedGrams(Departure $departure, ?int $except = null): int
    {
        return (int) ParcelAssignment::query()->where('departure_id', $departure->id)->whereNull('released_at')
            ->whereNull('unloaded_at')->when($except !== null, fn ($query) => $query->where('parcel_id', '!=', $except))
            ->join('parcels', 'parcels.id', '=', 'parcel_assignments.parcel_id')->sum('parcels.weight_grams');
    }

    private function settledCharge(Parcel $parcel, bool $return): bool
    {
        return $parcel->charges()
            ->where('return_leg', $return)
            ->whereNull('superseded_at')
            ->whereNotNull('settled_payment_id')
            ->whereHas('settledPayment', fn ($query) => $query->where('status', PaymentStatus::Confirmed))
            ->exists();
    }

    private function markTransit(Parcel $parcel, ParcelAssignment $assignment, CarbonInterface $departedAt): void
    {
        $status = $assignment->return_leg ? ParcelStatus::ReturnTransit : ParcelStatus::InTransit;
        $assignment->update(['transported_at' => $departedAt]);
        if ($parcel->status === $status) {
            return;
        }
        $parcel->update(['status' => $status]);
        $parcel->record(
            $assignment->return_leg ? ParcelEventKind::ReturnTransit->value : ParcelEventKind::InTransit->value,
            assignment: $assignment,
            observedAt: $departedAt,
            channel: 'system',
        );
        if (! $assignment->return_leg) {
            $this->notifications->milestone($parcel, 'in_transit');
        }
    }
}
