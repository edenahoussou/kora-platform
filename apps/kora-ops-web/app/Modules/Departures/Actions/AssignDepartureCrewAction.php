<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\PlannedDeparture;
use App\Modules\Departures\Services\PlanningService;
use App\Modules\Departures\Services\PublicationService;
use App\Modules\Departures\Services\RecurrenceService;
use App\Modules\Departures\Services\TemplateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Affecte les 4 postes d'équipage d'un départ sans toucher horaires, prix ni parcours. */
class AssignDepartureCrewAction
{
    public function __construct(
        private readonly TemplateService $templates,
        private readonly PlanningService $planning,
        private readonly PublicationService $publication,
        private readonly RecurrenceService $recurrence,
    ) {}

    /** @param array{driver_uuid: ?string, secondary_driver_uuid: ?string, conductor_uuid: ?string, mechanic_uuid: ?string} $crew */
    public function execute(Departure $departure, array $crew, User $actor): void
    {
        DB::transaction(function () use ($departure, $crew, $actor): void {
            $departure = Departure::query()->whereKey($departure->id)->lockForUpdate()->firstOrFail();
            if (! in_array($departure->getRawOriginal('status'), ['scheduled', 'boarding'], true)) {
                throw ValidationException::withMessages(['crew' => 'L’équipage ne peut plus être modifié : le départ est parti, clos ou annulé.']);
            }
            $this->templates->validateCrew($crew);

            $item = PlannedDeparture::query()->where('departure_id', $departure->id)->lockForUpdate()->first();
            if ($item !== null) {
                if ($this->planning->resourcesLocked($item)) {
                    throw ValidationException::withMessages(['crew' => 'Ressources verrouillées : le départ est déjà parti, arrivé ou sa date est passée.']);
                }
                $snapshot = array_replace($item->snapshot, $crew);
                $item->fill($this->recurrence->attributes($snapshot, $item->service_date->toDateString()));
                $this->publication->lockResources([$item]);
                $conflicts = $this->publication->conflicts($item);
                if ($conflicts !== []) {
                    throw ValidationException::withMessages(['crew' => $conflicts]);
                }
                $item->fill(['is_exception' => true, 'revision' => $item->revision + 1])->save();
                activity()->causedBy($actor)->performedOn($item)->withProperties(['operation' => 'assign'])->log('programming.exception');
                $ids = $item->only(['driver_id', 'secondary_driver_id', 'conductor_id', 'mechanic_id']);
            } else {
                $ids = [];
                foreach (['driver', 'secondary_driver', 'conductor', 'mechanic'] as $role) {
                    $ids[$role.'_id'] = $crew[$role.'_uuid'] === null ? null : User::query()->where('uuid', $crew[$role.'_uuid'])->value('id');
                }
                $departure->fill($ids);
                $this->publication->guardOperationalResources($departure);
            }

            $departure->forceFill($ids)->save();
        });
    }
}
