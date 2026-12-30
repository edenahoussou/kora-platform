<?php

namespace App\Modules\Parcels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\BusNetwork\Data\LineStatus;
use App\Modules\BusNetwork\Data\StopStatus;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Data\AgencyStatus;
use App\Modules\IdentityAccess\Models\Agency;
use App\Modules\KoraPoints\Models\KoraPoint;
use App\Modules\Parcels\Actions\DeleteParcelHubAction;
use App\Modules\Parcels\Actions\SaveParcelHubVersionAction;
use App\Modules\Parcels\Http\Requests\ParcelConfigurationRequest;
use App\Modules\Parcels\Http\Requests\ParcelGoodsCategoryRequest;
use App\Modules\Parcels\Http\Requests\ParcelOutOfGaugeItemRequest;
use App\Modules\Parcels\Http\Requests\ParcelSettingsRequest;
use App\Modules\Parcels\Http\Requests\ParcelTariffPolicyRequest;
use App\Modules\Parcels\Http\Requests\ParcelTariffSimulationRequest;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelDepartureCapacity;
use App\Modules\Parcels\Services\ParcelRouting;
use App\Modules\Parcels\Services\ParcelTariffCalculator;
use App\Modules\Parcels\Services\ParcelTariffVersionManager;
use App\Modules\Parcels\Services\ParcelTransport;
use App\Modules\Settings\Contracts\SettingsCoordinator;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\OperationsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** @group KORA OPS Paramètres Colis */
class ParcelConfigurationController extends Controller
{
    public function __construct(private ParcelAccess $access) {}

    /**
     * Consulter les lieux de dépôt et les trajets desservis.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function index(Request $request, GeneralSettings $settings, ParcelRouting $routing): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $canConfigure = $actor->can('parcels.configure');
        $canNetwork = $actor->can('parcels.network');
        abort_if(! $canNetwork && $actor->agency_id === null, 403);

        $hubModels = ParcelHub::query()->current()->with(['agency', 'koraPoint', 'stop'])->get();
        $routes = $routing->activeRoutes($hubModels)
            ->filter(fn (array $route): bool => $canNetwork || $this->access->canViewHub($actor, $route['origin'])
                || $this->access->canViewHub($actor, $route['destination']))->values();
        if (! $canNetwork) {
            $linkedIds = $routes->flatMap(fn (array $route): array => [$route['origin']->id, $route['destination']->id]);
            $hubModels = $hubModels->filter(fn (ParcelHub $hub): bool => $hub->agency_id === $actor->agency_id || $linkedIds->contains($hub->id))->values();
        }
        $isPartner = $actor->isKoraPointUser();
        $counterHubs = $hubModels->filter(fn (ParcelHub $hub): bool => $actor->agency_id !== null
            && $hub->agency_id === $actor->agency_id
            && $hub->agency?->status === AgencyStatus::Active
            && $hub->isActive()
            && $hub->stop !== null
            && ($isPartner
                ? $hub->kind === ParcelHub::KIND_PARTNER_POINT && $hub->koraPoint?->status === 'active'
                : $hub->kind === ParcelHub::KIND_AGENCY));
        $counterHub = $counterHubs->count() === 1 ? $counterHubs->first() : null;
        $visibleStopIds = $hubModels->pluck('stop_id')->filter()->unique()->values();
        $canCreateHubs = $actor->can('create', ParcelHub::class);
        $canManageHubs = $canCreateHubs || $hubModels->contains(fn (ParcelHub $hub): bool => $actor->can('update', $hub));
        $deletableIds = $hubModels->contains(fn (ParcelHub $hub): bool => $actor->can('delete', $hub))
            ? ParcelHub::query()->deletable()->pluck('id')
            : collect();
        $hubs = $hubModels->map(fn (ParcelHub $hub): array => [
            'uuid' => $hub->uuid, 'enabled' => $hub->enabled, 'supports_weighing' => $hub->supports_weighing, 'kind' => $hub->kind,
            'agency_uuid' => $hub->agency?->uuid, 'kora_point_uuid' => $hub->koraPoint?->uuid, 'stop_uuid' => $hub->stop?->uuid,
            'name' => $hub->counter_label ?: ($hub->agency->name ?? $hub->displayName()), 'city' => $hub->stop?->city, 'country' => $hub->stop?->country,
            'address' => $hub->stop?->name,
            'counter_label' => $hub->counter_label, 'contact_address' => $hub->address, 'phone' => $hub->phone,
            'hours_weekday' => $hub->hours_weekday, 'hours_weekend' => $hub->hours_weekend,
            'archived_at' => $hub->archived_at?->toIso8601String(),
            'deposit_allowed' => $actor->can('parcels.intake') && $this->access->canViewHub($actor, $hub),
            'can_update' => $actor->can('update', $hub),
            'can_archive' => $actor->can('archive', $hub),
            'can_delete' => $actor->can('delete', $hub),
            'deletable' => $deletableIds->contains($hub->id),
        ]);
        $options = [
            'internal_agencies' => $canManageHubs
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
            'partner_points' => $canManageHubs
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
                ->whereHas('line', fn ($query) => $query->where('status', LineStatus::Active))
                ->when(! $canNetwork, fn ($query) => $query->whereIn('id', $visibleStopIds))
                ->with(['line', 'physicalStop'])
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
                    'physical_stop_uuid' => $stop->physicalStop?->uuid,
                    'latitude' => $stop->physicalStop?->latitude !== null ? (float) $stop->physicalStop->latitude : ($stop->latitude !== null ? (float) $stop->latitude : null),
                    'longitude' => $stop->physicalStop?->longitude !== null ? (float) $stop->physicalStop->longitude : ($stop->longitude !== null ? (float) $stop->longitude : null),
                    'line_uuid' => $stop->line?->uuid,
                    'line_code' => $stop->line?->code,
                    'line_name' => $stop->line?->name,
                ]),
        ];

        return response()->json(['data' => [
            'currency' => $settings->currency,
            'hubs' => $hubs,
            'routes' => $routes->map(fn (array $route): array => [
                'origin_hub_uuid' => $route['origin']->uuid,
                'destination_hub_uuid' => $route['destination']->uuid,
            ]),
            'options' => $options,
            'counter' => [
                'agency_uuid' => $actor->agency?->uuid,
                'agency_name' => $actor->agency?->name,
                'is_partner' => $isPartner,
                'hub_uuid' => $counterHub?->uuid,
                'ambiguous' => $counterHubs->count() > 1,
            ],
            'permissions' => [
                'canConfigure' => $canConfigure,
                'canCreateHubs' => $canCreateHubs,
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

    public function tariffPolicy(Request $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $actor = $request->user();

        return response()->json(['data' => [
            'values' => $versions->describe($request->query('version_uuid')),
            'permissions' => [
                'canManage' => $actor?->can('parcels.configure') === true && $actor->can('parcels.tariffs') === true,
            ],
        ]]);
    }

    public function saveTariffPolicy(ParcelTariffPolicyRequest $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $version = $versions->saveDraft($request->validated(), $actor);

        return response()->json(['data' => [
            'values' => $versions->describe($version->uuid),
            'permissions' => ['canManage' => true],
        ]]);
    }

    public function createTariffDraft(Request $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        abort_unless($request->user()?->can('parcels.tariffs'), 403);
        $data = $request->validate([
            'blank' => ['sometimes', 'boolean'],
            'source_uuid' => ['exclude_if:blank,true', 'nullable', 'uuid', 'exists:parcel_tariff_versions,uuid'],
        ], [
            'source_uuid.uuid' => 'La version à copier est invalide. Actualisez la page et réessayez.',
            'source_uuid.exists' => 'La version à copier n’est plus disponible. Actualisez la page et réessayez.',
        ], [
            'source_uuid' => 'version à copier',
        ]);
        $actor = $request->user();
        $draft = $versions->createDraft($data['source_uuid'] ?? null, $actor, $request->boolean('blank'));

        return response()->json(['data' => ['values' => $versions->describe($draft->uuid)]], 201);
    }

    public function deleteTariffDraft(Request $request, string $versionUuid, ParcelTariffVersionManager $versions): Response
    {
        $this->access->require($request->user(), 'parcels.configure');
        abort_unless($request->user()?->can('parcels.tariffs'), 403);
        $versions->deleteDraft($versionUuid);

        return response()->noContent();
    }

    public function publishTariffVersion(Request $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        abort_unless($request->user()?->can('parcels.tariffs'), 403);
        $data = $request->validate([
            'version_uuid' => ['required', 'uuid', 'exists:parcel_tariff_versions,uuid'],
            'effective_at' => ['nullable', 'date', 'after_or_equal:now'],
        ], [
            'version_uuid.required' => 'Sélectionnez la grille à publier.',
            'version_uuid.uuid' => 'La version sélectionnée est invalide. Actualisez la page et réessayez.',
            'version_uuid.exists' => 'Cette grille n’est plus disponible. Actualisez la page et réessayez.',
            'effective_at.date' => 'La date d’entrée en vigueur doit être une date valide.',
            'effective_at.after_or_equal' => 'La date d’entrée en vigueur ne peut pas être dans le passé.',
        ], [
            'version_uuid' => 'version de la grille',
            'effective_at' => 'date d’entrée en vigueur',
        ]);
        $actor = $request->user();
        $effectiveAt = isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at']) : null;
        $version = $versions->publish($data['version_uuid'], $effectiveAt, $actor);

        return response()->json(['data' => ['values' => $versions->describe($version->uuid)]]);
    }

    public function simulateTariff(ParcelTariffSimulationRequest $request, ParcelTariffVersionManager $versions, ParcelTariffCalculator $calculator): JsonResponse
    {
        $data = $request->validated();
        $selectedUuid = $data['version_uuid'] ?? $versions->describe()['selected_version']['uuid'];
        $version = ParcelTariffVersion::query()->where('uuid', $selectedUuid)->firstOrFail();

        return response()->json(['data' => $calculator->simulate($version, [
            'weight_grams' => (int) ($data['weight_grams'] ?? 0),
            'is_out_of_gauge' => $request->boolean('is_out_of_gauge'),
            'out_of_gauge_items' => $data['out_of_gauge_items'] ?? [],
            'zone' => $data['zone'],
            'declared_value' => $data['declared_value'],
            'goods_category' => $data['goods_category'] ?? null,
            'surcharge_basis_points' => $data['surcharge_basis_points'] ?? null,
            'high_value_threshold_fcfa' => $data['high_value_threshold_fcfa'] ?? null,
            'rules' => $data['rules'] ?? null,
        ])]);
    }

    public function createGoodsCategory(ParcelGoodsCategoryRequest $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $category = $versions->addCategory([
            'version_uuid' => $request->string('version_uuid')->toString(),
            'code' => $request->string('code')->toString(),
            'label' => $request->string('label')->toString(),
            'provision_basis_points' => $request->integer('provision_basis_points'),
        ], $actor);

        return response()->json([
            'data' => [
                'category' => ['uuid' => $category->uuid, 'code' => $category->code, 'label' => $category->label, 'active' => true],
                'values' => $versions->describe($request->validated('version_uuid')),
            ],
        ], 201);
    }

    public function createOutOfGaugeItem(ParcelOutOfGaugeItemRequest $request, ParcelTariffVersionManager $versions): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $request->validated();
        $item = $versions->addOutOfGaugeItem([
            'version_uuid' => $data['version_uuid'],
            'code' => strtoupper($data['code']),
            'label' => $data['label'],
            'family' => $data['family'] ?? null,
            'handling_label' => $data['handling_label'] ?? null,
            'requires_registration_number' => filter_var($data['requires_registration_number'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'requires_fuel_drained' => filter_var($data['requires_fuel_drained'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'prices' => $data['prices'],
        ], $actor);

        return response()->json([
            'data' => [
                'item' => [
                    'uuid' => $item->uuid,
                    'code' => $item->code,
                    'label' => $item->label,
                    'family' => $item->family,
                    'handling_label' => $item->handling_label,
                    'requires_registration_number' => $item->requires_registration_number,
                    'requires_fuel_drained' => $item->requires_fuel_drained,
                    'active' => true,
                ],
                'values' => $versions->describe($data['version_uuid']),
            ],
        ], 201);
    }

    public function archiveOutOfGaugeItem(Request $request, string $code, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        abort_unless($request->user()?->can('parcels.tariffs'), 403);
        $data = $request->validate([
            'version_uuid' => ['required', 'uuid', 'exists:parcel_tariff_versions,uuid'],
        ]);
        $versions->archiveOutOfGaugeItem($code, $data['version_uuid']);

        return response()->json(['data' => ['values' => $versions->describe($data['version_uuid'])]]);
    }

    public function archiveGoodsCategory(Request $request, string $code, ParcelTariffVersionManager $versions): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        abort_unless($request->user()?->can('parcels.tariffs'), 403);
        $data = $request->validate([
            'version_uuid' => ['required', 'uuid', 'exists:parcel_tariff_versions,uuid'],
        ], [
            'version_uuid.required' => 'Sélectionnez la grille à modifier.',
            'version_uuid.uuid' => 'La version sélectionnée est invalide. Actualisez la page et réessayez.',
            'version_uuid.exists' => 'Cette grille n’est plus disponible. Actualisez la page et réessayez.',
        ], [
            'version_uuid' => 'version de la grille',
        ]);
        $versions->archiveCategory($code, $data['version_uuid']);

        return response()->json(['data' => ['values' => $versions->describe($data['version_uuid'])]]);
    }

    public function goodsCategories(Request $request): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');

        $categories = ParcelGoodsCategoryRecord::query()
            ->where('active', true)
            ->orderBy('label')
            ->get(['code', 'label'])
            ->map(fn (ParcelGoodsCategoryRecord $category): array => [
                'code' => $category->code,
                'label' => $category->label,
            ])->values();

        return response()->json(['data' => $categories]);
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
            'parcelRoutingMaxLegs' => $settings->parcelRoutingMaxLegs,
            'parcelRoutingConnectionMarginMinutes' => $settings->parcelRoutingConnectionMarginMinutes,
            'parcelRoutingMaxWaitHours' => $settings->parcelRoutingMaxWaitHours,
            'parcelIdentityOverrideEnabled' => $settings->parcelIdentityOverrideEnabled,
            'parcelWalletCashEnabled' => $settings->parcelWalletCashEnabled,
            'parcelCapacityPersonWeightGrams' => $settings->parcelCapacityPersonWeightGrams,
            'parcelCapacitySafetyMarginGrams' => $settings->parcelCapacitySafetyMarginGrams,
            'parcelPassengerBaggageAllowanceGrams' => $settings->parcelPassengerBaggageAllowanceGrams,
            'parcelPassengerBaggageExcessPerKgFcfa' => $settings->parcelPassengerBaggageExcessPerKgFcfa,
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
    public function hub(ParcelConfigurationRequest $request, SaveParcelHubVersionAction $saveVersion): JsonResponse
    {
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

        $edited = $request->filled('hub_uuid')
            ? ParcelHub::query()->where('uuid', $request->validated('hub_uuid'))->firstOrFail()
            : null;
        if ($edited !== null) {
            $this->assertEditable($edited);
            abort_unless($edited->agency_id === $agency->id && $edited->kora_point_id === $pointId, 422, __('parcels.deposit_identity_immutable'));
        }
        // Every current location but the one being saved.
        $others = fn () => ParcelHub::query()->current()->when(
            $edited !== null,
            fn ($query) => $query->whereKeyNot($edited?->id),
            fn ($query) => $query->where('stop_id', '!=', $stop->id),
        );

        abort_unless(strtoupper((string) $agency->country) === strtoupper((string) $stop->country), 422, __('parcels.deposit_hub_country_mismatch'));
        abort_if($kind === ParcelHub::KIND_AGENCY && $others()->where('agency_id', $agency->id)->exists(), 422, __('parcels.agency_already_linked'));
        abort_if($pointId !== null && $others()->where('kora_point_id', $pointId)->exists(), 422, __('parcels.point_already_linked'));
        abort_if($edited !== null && $others()->where('agency_id', $agency->id)->where('stop_id', $stop->id)->exists(), 422, __('parcels.agency_already_linked'));

        // Deux guichets d'une même ville doivent rester distinguables côté
        // app : le libellé de comptoir devient obligatoire, et unique dans
        // la ville, dès qu'un autre guichet y est déjà actif.
        if ($request->boolean('enabled')) {
            $siblings = $others()
                ->active()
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

        return DB::transaction(function () use ($request, $agency, $stop, $kind, $pointId, $edited, $saveVersion): JsonResponse {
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
            if ($edited === null) {
                $identity = ['agency_id' => $agency->id, 'stop_id' => $stop->id, 'replaced_at' => null];
                // Adding a location that already exists (archived, for instance) updates it.
                $existing = ParcelHub::query()->where($identity)->first();
                if ($existing !== null) {
                    Gate::authorize('update', $existing);
                }
                $hub = ParcelHub::query()->updateOrCreate($identity, $values);
            } else {
                $locked = ParcelHub::query()->lockForUpdate()->findOrFail($edited->id);
                $this->assertEditable($locked);
                $hub = $saveVersion->execute($locked, $stop->id, $values);
            }
            $hub->syncPreviousVersions();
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

    private function assertEditable(ParcelHub $hub): void
    {
        abort_if($hub->isReplaced(), 409, __('parcels.deposit_replaced'));
        abort_if($hub->isArchived(), 409, __('parcels.deposit_already_archived'));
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
        Gate::authorize('archive', $hub);

        return DB::transaction(function () use ($request, $hub): JsonResponse {
            $hub = ParcelHub::query()->lockForUpdate()->findOrFail($hub->id);
            abort_if($hub->isReplaced(), 409, __('parcels.deposit_replaced'));
            abort_if($hub->isArchived(), 409, __('parcels.deposit_already_archived'));
            $hub->update(['enabled' => false, 'archived_at' => now()]);
            $hub->syncPreviousVersions();
            activity('parcels')->performedOn($hub)->causedBy($request->user())->log('parcel_hub_archived');

            return response()->json(['data' => [
                'uuid' => $hub->uuid, 'enabled' => $hub->enabled, 'archived_at' => $hub->archived_at?->toIso8601String(),
            ]]);
        });
    }

    /**
     * Supprimer définitivement un lieu de dépôt jamais lié à un colis.
     *
     * @authenticated
     *
     * @response 204 {}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Ce lieu a déjà été lié à un colis. Archivez-le pour conserver l’historique."}
     */
    public function destroy(Request $request, ParcelHub $hub, DeleteParcelHubAction $action): Response
    {
        Gate::authorize('delete', $hub);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $action->execute($hub, $actor);

        return response()->noContent();
    }

    /**
     * Search time-feasible direct and connecting parcel itineraries.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Corridor is not configured or enabled."}
     */
    public function routing(ParcelConfigurationRequest $request, ParcelRouting $routing): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.view');
        $origin = ParcelHub::query()->where('uuid', $request->validated('origin_hub_uuid'))->with(['agency', 'stop'])->firstOrFail();
        $destination = ParcelHub::query()->where('uuid', $request->validated('destination_hub_uuid'))->with(['agency', 'stop'])->firstOrFail();
        abort_unless($this->access->canViewHub($request->user(), $origin) || $this->access->canViewHub($request->user(), $destination), 403);

        $routing->assertStructurallyRoutable($origin, $destination);
        $itineraries = $routing->search($origin, $destination, $request->integer('weight_grams'));

        return response()->json(['data' => [
            'origin_hub_uuid' => $origin->uuid,
            'destination_hub_uuid' => $destination->uuid,
            'horizon_days' => $routing->horizonDays(),
            'itineraries' => $itineraries->map(fn (array $itinerary): array => [
                'uuid' => $itinerary['uuid'],
                'departure_at' => $itinerary['departure_at']->toIso8601String(),
                'arrival_at' => $itinerary['arrival_at']?->toIso8601String(),
                'connections_count' => $itinerary['connections_count'],
                'capacity_status' => $itinerary['capacity_status'],
                'assignable' => $itinerary['assignable'],
                'transfer_wait_minutes' => $itinerary['transfer_wait_minutes'],
                'legs' => array_map(fn (array $leg): array => [
                    'departure_uuid' => $leg['departure']->uuid,
                    'line_code' => $leg['departure']->line?->code,
                    'line_name' => $leg['departure']->line?->name,
                    'bus_registration' => $leg['departure']->bus?->registration_number,
                    'departure_at' => $leg['departure_at']->toIso8601String(),
                    'arrival_at' => $leg['arrival_at']?->toIso8601String(),
                    'origin_stop_uuid' => $leg['origin_stop']->uuid,
                    'origin_physical_stop_uuid' => $leg['origin_stop']->physicalStop?->uuid,
                    'origin_name' => $leg['origin_stop']->name,
                    'origin_city' => $leg['origin_stop']->city,
                    'destination_stop_uuid' => $leg['destination_stop']->uuid,
                    'destination_physical_stop_uuid' => $leg['destination_stop']->physicalStop?->uuid,
                    'destination_name' => $leg['destination_stop']->name,
                    'destination_city' => $leg['destination_stop']->city,
                    'capacity_grams' => $leg['capacity_grams'],
                    'reserved_grams' => $leg['reserved_grams'],
                    'available_grams' => $leg['available_grams'],
                    'capacity_status' => $leg['capacity_status'],
                ], $itinerary['legs']),
            ]),
        ]]);
    }

    /**
     * Lister la capacité des départs desservant des lieux de dépôt actifs.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function capacityIndex(Request $request, ParcelRouting $routing, ParcelDepartureCapacity $calculator): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.network');

        $date = $request->validate(['date' => ['sometimes', 'required', 'date_format:Y-m-d']])['date'] ?? today(app(GeneralSettings::class)->timezone)->toDateString();
        $departures = $routing->activeHubDepartures($date)
            ->map(function (array $row) use ($calculator): array {
                $departure = $row['departure'];
                $budget = $row['budget'];
                $limit = $row['capacity_grams'];
                $estimate = $calculator->estimate($departure, $budget?->authorized_weight_grams, $budget?->empty_weight_grams);
                $maximum = $estimate['estimated_maximum_grams'];

                return [
                    'uuid' => $departure->uuid,
                    'line_code' => $departure->line?->code,
                    'line_name' => $departure->line?->name,
                    'bus_registration' => $departure->bus?->registration_number,
                    'departure_at' => $departure->scheduledDepartureAt()->toIso8601String(),
                    'status' => $departure->status,
                    'capacity_grams' => $budget === null ? $limit : $budget->capacity_grams,
                    'capacity_source' => $calculator->source($departure, $budget),
                    'reserved_grams' => $row['reserved_grams'],
                    'available_grams' => $limit === null || ($budget !== null && $maximum === null) ? null : max(0, $limit - $row['reserved_grams']),
                    'review_required' => $limit !== null && (
                        ($budget !== null && (
                            $maximum === null
                            || $estimate['estimated_loaded_weight_grams'] > $estimate['authorized_weight_grams']
                            || $budget->capacity_grams > $maximum
                        ))
                        || $row['reserved_grams'] > $limit
                    ),
                    ...$estimate,
                ];
            })
            ->sortBy(fn (array $row): string => $row['departure_at'])
            ->values();

        return response()->json(['data' => [
            'date' => $date,
            'horizon_days' => $routing->horizonDays(),
            'departures' => $departures,
        ]]);
    }

    /**
     * Configurer la capacité Colis du départ.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function capacity(ParcelConfigurationRequest $request, Departure $departure, ParcelTransport $transport): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.configure');
        $budget = $transport->capacity(
            $departure,
            $request->integer('capacity_grams'),
            $request->integer('authorized_weight_grams'),
            $request->integer('empty_weight_grams'),
        );
        activity('parcels')->performedOn($budget)->causedBy($request->user())->withProperties($request->validated())->log('parcel_capacity_configured');

        return response()->json(['data' => ['departure_uuid' => $departure->uuid, 'capacity_grams' => $budget->capacity_grams]]);
    }
}
