<?php

namespace App\Modules\Parcels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Data\LineStatus;
use App\Modules\BusNetwork\Data\StopStatus;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Data\AgencyStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Parcels\Http\Requests\ParcelConfigurationRequest;
use App\Modules\Parcels\Http\Requests\ParcelSettingsRequest;
use App\Modules\Parcels\Http\Requests\ParcelTariffPolicyRequest;
use App\Modules\Parcels\Models\ParcelCorridor;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelTariffRule;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelPricing;
use App\Modules\Parcels\Services\ParcelRouting;
use App\Modules\Parcels\Services\ParcelTariffPolicy;
use App\Modules\Parcels\Services\ParcelTransport;
use App\Modules\Parcels\Settings\ParcelTariffSettings;
use App\Modules\Settings\Contracts\SettingsCoordinator;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** @group KORA OPS Paramètres Colis */
class ParcelConfigurationController extends Controller
{
    public function __construct(private ParcelAccess $access) {}

    /**
     * Consulter les hubs, corridors et tarifs.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function index(Request $request, GeneralSettings $settings): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $canConfigure = $actor->can('parcels.configure');
        $canNetwork = $actor->can('parcels.network');
        $canConfigureNetwork = $canConfigure && $canNetwork;
        abort_if(! $canNetwork && $actor->agency_id === null, 403);

        $corridors = ParcelCorridor::query()
            ->with(['originHub', 'destinationHub', 'tariffs'])
            ->when(! $canNetwork, fn ($query) => $query->where(fn ($scope) => $scope
                ->whereRelation('originHub', 'agency_id', $actor->agency_id)
                ->orWhereRelation('destinationHub', 'agency_id', $actor->agency_id)))
            ->get();
        $visibleHubIds = $canNetwork ? null : $corridors
            ->flatMap(fn (ParcelCorridor $corridor): array => [$corridor->origin_hub_id, $corridor->destination_hub_id])
            ->merge(ParcelHub::query()->where('agency_id', $actor->agency_id)->pluck('id'))
            ->filter()->unique()->values();
        $hubModels = ParcelHub::query()
            ->with(['agency', 'koraPoint', 'stop'])
            ->when($visibleHubIds !== null, fn ($query) => $query->whereIn('id', $visibleHubIds))
            ->get();
        $visibleStopIds = $hubModels->pluck('stop_id')->filter()->unique()->values();
        $hubs = $hubModels->map(fn (ParcelHub $hub): array => [
            'uuid' => $hub->uuid, 'enabled' => $hub->enabled, 'supports_weighing' => $hub->supports_weighing, 'kind' => $hub->kind,
            'agency_uuid' => $hub->agency?->uuid, 'kora_point_uuid' => $hub->koraPoint?->uuid, 'stop_uuid' => $hub->stop?->uuid,
            'name' => $hub->agency?->name, 'city' => $hub->stop?->city, 'country' => $hub->stop?->country,
            'address' => $hub->stop?->name,
            'archived_at' => $hub->archived_at?->toIso8601String(),
            'deposit_allowed' => $actor->can('parcels.intake') && $this->access->canViewHub($actor, $hub),
        ]);
        $corridors = $corridors->map(fn (ParcelCorridor $corridor): array => [
            'uuid' => $corridor->uuid, 'origin_hub_uuid' => $corridor->originHub?->uuid, 'origin_hub_kind' => $corridor->originHub?->kind, 'destination_hub_uuid' => $corridor->destinationHub?->uuid,
            ...$corridor->only(['enabled', 'wallet_cash_enabled']),
            'tariffs' => $corridor->tariffs->sortByDesc('id')->when(! $canNetwork, fn ($tariffs) => $tariffs->take(1))->values()->map(fn ($tariff) => $tariff->only([
                'uuid', 'deposit_kind', 'version', 'base_amount', 'step_amount', 'step_grams', 'maximum_grams', 'return_amount', 'created_at',
            ])),
        ]);

        $options = [
            'internal_agencies' => $canConfigureNetwork
                ? Agency::query()
                    ->where('kind', 'internal')
                    ->where('status', AgencyStatus::Active->value)
                    ->orderBy('name')
                    ->get(['uuid', 'name', 'city', 'country'])
                    ->map(fn (Agency $agency): array => [
                        'uuid' => $agency->uuid,
                        'name' => $agency->name,
                        'city' => $agency->city,
                        'country' => $agency->country,
                    ])
                : [],
            'partner_points' => $canConfigureNetwork
                ? KoraPoint::query()
                    ->where('status', 'active')
                    ->whereHas('agency', fn ($query) => $query
                        ->where('kind', 'partner')
                        ->where('status', AgencyStatus::Active->value))
                    ->with('agency')
                    ->orderBy('address')
                    ->get()
                    ->map(fn (KoraPoint $point): array => [
                        'uuid' => $point->uuid,
                        'agency_uuid' => $point->agency?->uuid,
                        'agency_name' => $point->agency?->name,
                        'agency_country' => $point->agency?->country,
                        'address' => $point->address,
                        'responsible_name' => $point->responsible_name,
                    ])
                : [],
            'stops' => Stop::query()
                ->where('status', 'active')
                ->whereHas('line', fn ($query) => $query->where('status', 'active'))
                ->when(! $canNetwork, fn ($query) => $query->whereIn('id', $visibleStopIds))
                ->with('line')
                ->orderBy('country')
                ->orderBy('city')
                ->orderBy('stop_order')
                ->get()
                ->map(fn (Stop $stop): array => [
                    'uuid' => $stop->uuid,
                    'name' => $stop->name,
                    'city' => $stop->city,
                    'country' => $stop->country,
                    'stop_order' => $stop->stop_order,
                    'line_uuid' => $stop->line?->uuid,
                    'line_code' => $stop->line?->code,
                    'line_name' => $stop->line?->name,
                ]),
        ];

        return response()->json(['data' => [
            'currency' => $settings->currency,
            'hubs' => $hubs,
            'corridors' => $corridors,
            'options' => $options,
            'counter' => [
                'agency_uuid' => $actor->agency?->uuid,
                'agency_name' => $actor->agency?->name,
                'is_partner' => $actor->isKoraPointUser(),
                'hub_uuid' => $hubModels->firstWhere('agency_id', $actor->agency_id)?->uuid,
            ],
            'permissions' => [
                'canConfigure' => $canConfigure,
                'canPublishTariffs' => $actor->can('parcels.tariffs'),
                'canIntake' => $actor->can('parcels.intake'),
            ],
        ]]);
    }

    /**
     * Consulter les paramètres runtime Colis.
     *
     * @authenticated
     *
     * @response 200 {"data":{"values":{}}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function settings(Request $request, OperationsSettings $settings): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.network');

        return response()->json(['data' => [
            'values' => $this->parcelSettingsValues($settings),
            'permissions' => ['canManage' => $request->user()?->can('parcels.configure') === true],
        ]]);
    }

    /**
     * Mettre à jour les paramètres runtime Colis.
     *
     * @authenticated
     *
     * @response 200 {"data":{"values":{}}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 422 {"message":"Les paramètres Colis sont incohérents."}
     */
    public function saveSettings(
        ParcelSettingsRequest $request,
        SettingsCoordinator $coordinator,
    ): JsonResponse {
        $this->access->require($request->user(), 'parcels.configure');
        $coordinator->updateParcelSettings($request->validated(), $request->user());

        return response()->json(['data' => [
            'values' => $this->parcelSettingsValues(app(OperationsSettings::class)),
            'permissions' => ['canManage' => true],
        ]]);
    }

    /**
     * Consulter la politique tarifaire éditable.
     *
     * Une décision non arbitrée n'a simplement pas de règle : elle revient dans
     * `pending`, jamais à zéro.
     *
     * @authenticated
     *
     * @response 200 {"data":{"values":{},"pending":[]}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function tariffPolicy(Request $request, ParcelTariffPolicy $policy): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $actor = $request->user();

        return response()->json(['data' => [
            'values' => $policy->describe(),
            'permissions' => [
                'canManage' => $actor?->can('parcels.configure') === true && $actor->can('parcels.tariffs') === true,
            ],
        ]]);
    }

    /**
     * Enregistrer la politique tarifaire.
     *
     * Le moteur ne peut pas être activé tant qu'il reste une décision en
     * attente ; il est alors désactivé et la requête est refusée.
     *
     * @authenticated
     *
     * @response 200 {"data":{"values":{},"pending":[]}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 422 {"message":"La politique tarifaire est incomplète."}
     */
    public function saveTariffPolicy(ParcelTariffPolicyRequest $request, ParcelTariffPolicy $policy): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');

        DB::transaction(function () use ($request): void {
            ParcelTariffRule::query()->delete();

            foreach ($request->input('rules', []) as $rule) {
                ParcelTariffRule::query()->create([
                    'kind' => $rule['kind'],
                    'scope' => $rule['scope'] ?? null,
                    'from_grams' => $rule['from_grams'] ?? null,
                    'to_grams' => $rule['to_grams'] ?? null,
                    'amount_fcfa' => $rule['amount_fcfa'] ?? null,
                    'basis_points' => $rule['basis_points'] ?? null,
                    'multiplier' => $rule['multiplier'] ?? null,
                    'active' => true,
                    'notes' => $rule['notes'] ?? null,
                ]);
            }

            $settings = app(ParcelTariffSettings::class);
            $settings->outOfGaugeMode = (string) $request->input('out_of_gauge_mode');
            $settings->arbitrationNote = $request->input('arbitration_note');
            $settings->engineEnabled = $request->boolean('engine_enabled');
            $settings->save();
        });

        if ($request->boolean('engine_enabled') && $policy->pending() !== []) {
            $settings = app(ParcelTariffSettings::class);
            $settings->engineEnabled = false;
            $settings->save();

            throw ValidationException::withMessages([
                'engine_enabled' => __('parcels.tariff_policy_incomplete'),
            ]);
        }

        return response()->json(['data' => [
            'values' => $policy->describe(),
            'permissions' => ['canManage' => true],
        ]]);
    }

    /** @return array<string, int|bool> */
    private function parcelSettingsValues(OperationsSettings $settings): array
    {
        return [
            'parcelIntakeExpiryHours' => $settings->parcelIntakeExpiryHours,
            'parcelMinimumWeightGrams' => $settings->parcelMinimumWeightGrams,
            'parcelMaximumWeightGrams' => $settings->parcelMaximumWeightGrams,
            'parcelCashDeclarationThresholdFcfa' => $settings->parcelCashDeclarationThresholdFcfa,
            'parcelFirstReminderDays' => $settings->parcelFirstReminderDays,
            'parcelSecondReminderDays' => $settings->parcelSecondReminderDays,
            'parcelReturnDays' => $settings->parcelReturnDays,
            'parcelHandoffMaxAttempts' => $settings->parcelHandoffMaxAttempts,
            'parcelFiscalAlertHours' => $settings->parcelFiscalAlertHours,
            'parcelRoutingHorizonDays' => $settings->parcelRoutingHorizonDays,
            'parcelIdentityOverrideEnabled' => $settings->parcelIdentityOverrideEnabled,
        ];
    }

    /**
     * Configurer un hub de dépôt et retrait.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function hub(ParcelConfigurationRequest $request): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        $stop = Stop::query()->with('line')->where('uuid', $request->validated('stop_uuid'))->firstOrFail();
        abort_unless($stop->status === StopStatus::Active, 422, __('parcels.deposit_stop_inactive'));
        abort_unless($stop->line !== null && $stop->line->status === LineStatus::Active, 422, __('parcels.deposit_stop_no_active_line'));

        if ($request->filled('kora_point_uuid')) {
            $point = KoraPoint::query()->where('uuid', $request->validated('kora_point_uuid'))->with('agency')->firstOrFail();
            $agency = $point->agency;
            abort_unless($agency !== null && $agency->kind === 'partner' && $agency->status === AgencyStatus::Active, 422, __('parcels.point_no_partner_agency'));
            abort_unless($point->status === 'active', 422, __('parcels.point_inactive'));
            $kind = ParcelHub::KIND_PARTNER_POINT;
            $pointId = $point->id;
        } else {
            $agency = Agency::query()->where('uuid', $request->validated('agency_uuid'))->where('kind', 'internal')->firstOrFail();
            abort_unless($agency->status === AgencyStatus::Active, 422, __('parcels.agency_inactive'));
            $kind = ParcelHub::KIND_AGENCY;
            $pointId = null;
        }

        abort_unless(strtoupper((string) $agency->country) === strtoupper((string) $stop->country), 422, __('parcels.deposit_hub_country_mismatch'));
        abort_if($kind === ParcelHub::KIND_AGENCY && ParcelHub::query()->where('agency_id', $agency->id)->where('stop_id', '!=', $stop->id)->exists(), 422, __('parcels.agency_already_linked'));
        abort_if($pointId !== null && ParcelHub::query()->where('kora_point_id', $pointId)->where('stop_id', '!=', $stop->id)->exists(), 422, __('parcels.point_already_linked'));

        // Deux guichets d'une même ville doivent rester distinguables côté
        // app : le libellé de comptoir devient obligatoire, et unique dans
        // la ville, dès qu'un autre guichet y est déjà actif.
        if ($request->boolean('enabled')) {
            $siblings = ParcelHub::query()
                ->active()
                ->where('stop_id', '!=', $stop->id)
                ->whereHas('stop', fn ($query) => $query
                    ->where('city', $stop->city)
                    ->where('country', $stop->country))
                ->get();

            if ($siblings->isNotEmpty()) {
                $label = trim((string) $request->validated('counter_label'));
                abort_if($label === '', 422, __('parcels.counter_label_required_same_city'));
                abort_if(
                    $siblings->contains(fn (ParcelHub $hub): bool => strcasecmp(trim((string) $hub->counter_label), $label) === 0),
                    422,
                    __('parcels.counter_label_already_used'),
                );
            }
        }

        return DB::transaction(function () use ($request, $agency, $stop, $kind, $pointId): JsonResponse {
            $values = [
                'kora_point_id' => $pointId,
                'kind' => $kind,
                'enabled' => $request->boolean('enabled'),
                'archived_at' => null,
            ];
            if ($request->has('supports_weighing')) {
                $values['supports_weighing'] = $request->boolean('supports_weighing');
            }
            foreach (['counter_label', 'address', 'phone', 'hours_weekday', 'hours_weekend'] as $field) {
                if ($request->has($field)) {
                    $values[$field] = $request->validated($field);
                }
            }
            $hub = ParcelHub::query()->updateOrCreate(
                ['agency_id' => $agency->id, 'stop_id' => $stop->id],
                $values,
            );
            activity('parcels')->performedOn($hub)->causedBy($request->user())->withProperties($request->validated())->log('parcel_hub_configured');

            return response()->json(['data' => [
                'uuid' => $hub->uuid, 'kind' => $hub->kind, 'enabled' => $hub->enabled,
                'supports_weighing' => $hub->supports_weighing,
                'counter_label' => $hub->counter_label,
                'address' => $hub->address,
                'phone' => $hub->phone,
                'hours' => ['weekday' => $hub->hours_weekday, 'weekend' => $hub->hours_weekend],
                'kora_point_uuid' => $hub->koraPoint?->uuid, 'archived_at' => $hub->archived_at?->toIso8601String(),
            ]]);
        });
    }

    /**
     * Archive a deposit location without deleting its history.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Ce lieu de dépôt est déjà archivé."}
     */
    public function archive(Request $request, ParcelHub $hub): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');

        return DB::transaction(function () use ($request, $hub): JsonResponse {
            $hub = ParcelHub::query()->lockForUpdate()->findOrFail($hub->id);
            abort_if($hub->isArchived(), 409, __('parcels.deposit_already_archived'));
            $hub->update(['enabled' => false, 'archived_at' => now()]);
            activity('parcels')->performedOn($hub)->causedBy($request->user())->log('parcel_hub_archived');

            return response()->json(['data' => [
                'uuid' => $hub->uuid, 'enabled' => $hub->enabled, 'archived_at' => $hub->archived_at?->toIso8601String(),
            ]]);
        });
    }

    /**
     * List the departures that can actually carry a parcel from one hub to another.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Corridor is not configured or enabled."}
     */
    public function routing(ParcelConfigurationRequest $request, ParcelRouting $routing, DepartureStopTimeResolver $stopTimes): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $origin = ParcelHub::query()->where('uuid', $request->validated('origin_hub_uuid'))->with(['agency', 'stop'])->firstOrFail();
        $destination = ParcelHub::query()->where('uuid', $request->validated('destination_hub_uuid'))->with(['agency', 'stop'])->firstOrFail();
        abort_unless($this->access->canViewHub($request->user(), $origin) || $this->access->canViewHub($request->user(), $destination), 403);

        $corridor = ParcelCorridor::query()
            ->where('origin_hub_id', $origin->id)->where('destination_hub_id', $destination->id)->first();
        abort_if($corridor === null || ! $corridor->enabled || ! $routing->isActiveHub($origin) || ! $routing->isActiveHub($destination), 409, __('parcels.corridor_not_enabled'));

        $availability = $routing->availability($origin, $destination);
        $originStop = $origin->stop;
        $destinationStop = $destination->stop;

        return response()->json(['data' => [
            'origin_hub_uuid' => $origin->uuid,
            'destination_hub_uuid' => $destination->uuid,
            'horizon_days' => $routing->horizonDays(),
            'departures' => $availability->map(fn (array $row): array => [
                'uuid' => $row['departure']->uuid,
                'line_code' => $row['departure']->line?->code,
                'line_name' => $row['departure']->line?->name,
                'departure_at' => $row['departure']->scheduledDepartureAt()->toIso8601String(),
                'status' => $row['departure']->status,
                'capacity_grams' => $row['capacity_grams'],
                'reserved_grams' => $row['reserved_grams'],
                'available_grams' => $row['capacity_grams'] === null ? null : max(0, $row['capacity_grams'] - $row['reserved_grams']),
                'stops' => $this->departureStops($row['departure'], $originStop, $destinationStop, $stopTimes),
            ]),
        ]]);
    }

    /**
     * The ordered stops actually served by this departure, with local hours.
     *
     * @return list<array<string, mixed>>
     */
    private function departureStops(Departure $departure, ?Stop $origin, ?Stop $destination, DepartureStopTimeResolver $stopTimes): array
    {
        $stops = $departure->tripStops()->values();
        $originIndex = $origin === null ? null : $stops->search(fn (Stop $stop): bool => $stop->is($origin));
        $destinationIndex = $destination === null ? null : $stops->search(fn (Stop $stop): bool => $stop->is($destination));

        if ($originIndex !== false && $originIndex !== null && $destinationIndex !== false && $destinationIndex !== null && $destinationIndex >= $originIndex) {
            $stops = $stops->slice($originIndex, $destinationIndex - $originIndex + 1)->values();
        }

        return array_values($stops->map(function (Stop $stop, int $index) use ($departure, $origin, $destination, $stopTimes): array {
            $arrival = $stopTimes->arrivalAt($departure, $stop);
            $departureAt = $stopTimes->departureAt($departure, $stop);
            $timezone = $stopTimes->timezoneFor($departure, $stop);

            return [
                'uuid' => $stop->uuid,
                'name' => $stop->name,
                'city' => $stop->city,
                'country' => $stop->country,
                'stop_order' => $stop->stop_order,
                'position' => $index + 1,
                'arrival_at' => $arrival?->setTimezone($timezone)->toIso8601String(),
                'departure_at' => $departureAt?->setTimezone($timezone)->toIso8601String(),
                'timezone' => $timezone,
                'is_origin' => $origin !== null && $stop->is($origin),
                'is_destination' => $destination !== null && $stop->is($destination),
            ];
        })->all());
    }

    /**
     * Lister la capacité des départs des corridors actifs.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function capacityIndex(Request $request, ParcelRouting $routing): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.network');

        $corridors = ParcelCorridor::query()
            ->where('enabled', true)
            ->with(['originHub.stop', 'destinationHub.stop'])
            ->get();
        $available = $routing->filterOperationallyAvailable($corridors);
        $rows = [];

        foreach ($available as $corridor) {
            if ($corridor->originHub === null || $corridor->destinationHub === null) {
                continue;
            }

            foreach ($routing->availability($corridor->originHub, $corridor->destinationHub) as $row) {
                $departure = $row['departure'];
                $uuid = $departure->uuid;

                if (! isset($rows[$uuid])) {
                    $rows[$uuid] = [
                        'uuid' => $uuid,
                        'line_code' => $departure->line?->code,
                        'line_name' => $departure->line?->name,
                        'departure_at' => $departure->scheduledDepartureAt()->toIso8601String(),
                        'status' => $departure->status,
                        'capacity_grams' => $row['capacity_grams'],
                        'reserved_grams' => $row['reserved_grams'],
                        'available_grams' => $row['capacity_grams'] === null ? null : max(0, $row['capacity_grams'] - $row['reserved_grams']),
                        'corridor_uuids' => [],
                    ];
                }

                $rows[$uuid]['corridor_uuids'][] = $corridor->uuid;
            }
        }

        $departures = collect($rows)
            ->map(function (array $row): array {
                $row['corridor_uuids'] = array_values(array_unique($row['corridor_uuids']));

                return $row;
            })
            ->sortBy(fn (array $row): string => $row['departure_at'])
            ->values();

        return response()->json(['data' => [
            'horizon_days' => $routing->horizonDays(),
            'departures' => $departures,
        ]]);
    }

    /**
     * Configurer et activer un corridor Colis.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du corridor."}
     */
    public function corridor(
        ParcelConfigurationRequest $request,
        ParcelPricing $pricing,
        ParcelRouting $routing,
        IntegrationsSettings $integrations,
    ): JsonResponse {
        $this->access->require($request->user(), 'parcels.configure');
        $origin = ParcelHub::query()->where('uuid', $request->validated('origin_hub_uuid'))->with('stop')->firstOrFail();
        $destination = ParcelHub::query()->where('uuid', $request->validated('destination_hub_uuid'))->with('stop')->firstOrFail();
        abort_unless($origin->stop !== null && $destination->stop !== null
            && ($origin->stop->city !== $destination->stop->city || $origin->stop->country !== $destination->stop->country), 422);

        return DB::transaction(function () use ($request, $origin, $destination, $pricing, $routing, $integrations): JsonResponse {
            $keys = ['origin_hub_id' => $origin->id, 'destination_hub_id' => $destination->id];
            $corridor = ParcelCorridor::query()->where($keys)->lockForUpdate()->first() ?? new ParcelCorridor($keys);
            $corridor->fill(Arr::except($request->validated(), ['origin_hub_uuid', 'destination_hub_uuid']));
            if ($corridor->enabled) {
                $routing->assertStructurallyRoutable($origin, $destination);
                abort_unless($corridor->exists, 409, __('parcels.corridor_tariff_before_activation'));
                $pricing->ensureOpen($corridor);
                $fiscalCountry = strtoupper(trim($integrations->emecfCountry));
                abort_if($fiscalCountry === '', 409, __('parcels.no_fiscal_country'));
                abort_unless(
                    strtoupper((string) $origin->agency?->country) === $fiscalCountry,
                    409,
                    __('parcels.fiscal_provider_unsupported'),
                );
                $pricing->calculate($corridor, 1);
            }
            $corridor->save();
            activity('parcels')->performedOn($corridor)->causedBy($request->user())->withProperties($request->validated())->log('parcel_corridor_configured');

            return response()->json(['data' => ['uuid' => $corridor->uuid, 'enabled' => $corridor->enabled, 'routing' => $routing->isStructurallyRoutable($origin, $destination)]]);
        });
    }

    /**
     * Publier une version de tarif.
     *
     * @authenticated
     *
     * @response 201 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function tariff(ParcelConfigurationRequest $request, ParcelCorridor $corridor): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.tariffs');

        return DB::transaction(function () use ($request, $corridor): JsonResponse {
            $corridor = ParcelCorridor::query()->with('originHub')->lockForUpdate()->findOrFail($corridor->id);
            $depositKind = (string) $corridor->originHub?->kind;
            abort_if($depositKind === '', 409, __('parcels.deposit_kind_incomplete'));
            $requestedKind = $request->validated('deposit_kind');

            if (is_string($requestedKind) && $requestedKind !== $depositKind) {
                throw ValidationException::withMessages([
                    'deposit_kind' => 'La grille tarifaire doit correspondre au type de lieu de dépôt du corridor.',
                ]);
            }

            $version = (int) $corridor->tariffs()
                ->where('deposit_kind', $depositKind)
                ->max('version') + 1;
            $attributes = $request->safe()->except('deposit_kind') + [
                'deposit_kind' => $depositKind,
                'version' => $version,
                'created_by' => $request->user()->id,
            ];
            $tariff = $corridor->tariffs()->create($attributes);
            activity('parcels')->performedOn($tariff)->causedBy($request->user())->withProperties($attributes)->log('parcel_tariff_published');

            return response()->json(['data' => [
                'uuid' => $tariff->uuid,
                'deposit_kind' => $tariff->deposit_kind,
                'version' => $tariff->version,
            ]], 201);
        });
    }

    /**
     * Configurer la capacité Colis du départ.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du corridor."}
     */
    public function capacity(ParcelConfigurationRequest $request, Departure $departure, ParcelTransport $transport): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        $budget = $transport->capacity($departure, $request->integer('capacity_grams'));
        activity('parcels')->performedOn($budget)->causedBy($request->user())->withProperties($request->validated())->log('parcel_capacity_configured');

        return response()->json(['data' => ['departure_uuid' => $departure->uuid, 'capacity_grams' => $budget->capacity_grams]]);
    }
}
