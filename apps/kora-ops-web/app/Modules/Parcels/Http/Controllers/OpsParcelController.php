<?php

namespace App\Modules\Parcels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Cash\Data\CashLedgerKind;
use App\Modules\Cash\Data\CashLedgerStatus;
use App\Modules\Cash\Data\CashSessionStatus;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Services\CrewDepartureScope;
use App\Modules\Fiscalization\Data\FiscalInvoiceDocumentKind;
use App\Modules\Fiscalization\Data\FiscalInvoiceStatus;
use App\Modules\Fiscalization\Models\FiscalInvoice;
use App\Modules\Fiscalization\Models\FiscalSyncAttempt;
use App\Modules\IdentityAccess\Data\AgencyStatus;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Models\TerminalP501;
use App\Modules\Parcels\Actions\DirectCounterSaleAction;
use App\Modules\Parcels\Data\ParcelStatus;
use App\Modules\Parcels\Http\Requests\DirectCounterSaleRequest;
use App\Modules\Parcels\Http\Requests\ParcelConfigurationRequest;
use App\Modules\Parcels\Http\Requests\ParcelIntakeRequest;
use App\Modules\Parcels\Http\Requests\ParcelOperationRequest;
use App\Modules\Parcels\Http\Requests\ParcelPaymentRequest;
use App\Modules\Parcels\Http\Resources\ParcelIncidentResource;
use App\Modules\Parcels\Http\Resources\ParcelQuoteResource;
use App\Modules\Parcels\Http\Resources\ParcelResource;
use App\Modules\Parcels\Jobs\FiscalizeParcelInvoiceJob;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelIncident;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
use App\Modules\Parcels\Models\ParcelTariffVersion;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelDocuments;
use App\Modules\Parcels\Services\ParcelFinance;
use App\Modules\Parcels\Services\ParcelHandoff;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelManifest;
use App\Modules\Parcels\Services\ParcelNotifications;
use App\Modules\Parcels\Services\ParcelPayments;
use App\Modules\Parcels\Services\ParcelPricing;
use App\Modules\Parcels\Services\ParcelReceipts;
use App\Modules\Parcels\Services\ParcelRouting;
use App\Modules\Parcels\Services\ParcelTrackingMap;
use App\Modules\Parcels\Services\ParcelTransport;
use App\Modules\Parcels\Services\ParcelZoneResolver;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\AgencyPaymentAccount;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Support\Services\DocumentBrandingService;
use App\Modules\Ticketing\Actions\GenerateTicketQrCodeAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** @group KORA OPS Colis */
class OpsParcelController extends Controller
{
    public function __construct(
        private ParcelAccess $access,
        private ParcelTransport $transport,
        private ParcelHandoff $handoff,
        private ParcelManifest $manifest,
    ) {}

    public function listView(Request $request): InertiaResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $canIntake = $actor->can('parcels.intake');

        return Inertia::render('parcels', [
            'canIntake' => $canIntake,
            'canOpenCounter' => ($canIntake && ($actor->agency_id !== null || $actor->isKoraPointUser()))
                || $this->access->usesCotonouCounterFallback($actor),
        ]);
    }

    /**
     * Lister et filtrer les colis du périmètre OPS.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function list(ParcelOperationRequest $request): AnonymousResourceCollection
    {
        $query = $this->access->operations($request->user());
        $data = $request->validated();
        if (isset($data['counter_hub'])) {
            // A resumed pre-registration keeps the counter on a replaced version: list those of the current one.
            $hub = ParcelHub::query()->where('enabled', true)->whereNull('archived_at')
                ->where('uuid', $data['counter_hub'])->firstOrFail();
            if ($hub->isReplaced()) {
                $hub = ParcelHub::query()->findOrFail($hub->replaced_by_id);
            }
            $actor = $request->user();
            abort_unless(
                ($actor->agency_id === $hub->agency_id && $actor->can('parcels.intake'))
                    || ($this->access->usesCotonouCounterFallback($actor) && $this->access->isCotonouCounterHub($hub)),
                403,
            );
            $query->whereIn('deposit_hub_id', $hub->versionIds())
                ->whereIn('status', Parcel::COUNTER_RESUMABLE_STATUSES)
                ->where('expires_at', '>', now());
        }
        $query->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(isset($data['reference']), fn ($query) => $query->where('reference', $data['reference']));

        return ParcelResource::collection($query->with(ParcelResource::relations())->latest('id')->paginate(25));
    }

    /**
     * Compter les colis par statut.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function indicators(Request $request): JsonResponse
    {
        $query = $this->access->operations($request->user());
        $counts = (clone $query)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return response()->json([
            'data' => $counts,
            'meta' => [
                'total' => (int) $counts->sum(),
                'awaiting_reception' => $this->awaitingReception(clone $query, $request->user()),
                'available' => (int) ($counts['available'] ?? 0),
                'returns_to_handle' => (int) ($counts['return_pending'] ?? 0)
                    + (int) ($counts['return_arrived'] ?? 0)
                    + (clone $query)->where('status', ParcelStatus::Returned)->whereNull('return_handed_over_at')->count(),
                'withdrawn_today' => (clone $query)->whereHas('events', fn ($events) => $events
                    ->where('kind', 'withdrawn')->whereDate('observed_at', now()->toDateString()))->count(),
            ],
        ]);
    }

    /**
     * Colis que l'agence peut réellement réceptionner : arrivés chez elle, ou
     * revenus à son guichet de dépôt. Tout le réseau pour les profils réseau.
     *
     * @param  Builder<Parcel>  $query
     */
    private function awaitingReception(Builder $query, User $actor): int
    {
        $network = $actor->can('parcels.network');

        return $query->where(fn (Builder $waiting) => $waiting
            ->where(fn (Builder $arrived) => $arrived->where('status', ParcelStatus::Arrived)
                ->when(! $network, fn (Builder $own) => $own->whereRelation('destinationHub', 'agency_id', $actor->agency_id)))
            ->orWhere(fn (Builder $returned) => $returned->where('status', ParcelStatus::ReturnArrived)
                ->when(! $network, fn (Builder $own) => $own->whereRelation('depositHub', 'agency_id', $actor->agency_id))))
            ->count();
    }

    /**
     * Consulter un dossier Colis.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function show(Request $request, Parcel $parcel): JsonResponse
    {
        $actor = $request->user();
        $scoped = $this->access->operations($actor)->with(ParcelResource::detailRelations())->findOrFail($parcel->id);
        $depositHub = $scoped->depositHub;
        $destinationHub = $scoped->destinationHub;
        $canReadContacts = ($actor->can('parcels.intake') && $depositHub !== null && $this->access->canViewHub($actor, $depositHub))
            || ($actor->can('parcels.handoff') && $destinationHub !== null && $this->access->canViewHub($actor, $destinationHub));

        return (new ParcelResource($scoped))->additional([
            'contacts' => $canReadContacts ? [
                'sender_phone' => $scoped->sender_phone,
                'recipient_phone' => $scoped->recipient_phone,
            ] : null,
        ])->response()->header('Cache-Control', 'private, no-store');
    }

    /**
     * Suivre le parcours du colis : itinéraire prévu, trajet parcouru,
     * position du bus et étapes. Réservé aux utilisateurs OPS habilités.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function tracking(Request $request, Parcel $parcel, ParcelTrackingMap $tracking): JsonResponse
    {
        $scoped = $this->access->operations($request->user())->findOrFail($parcel->id);

        return response()->json(['data' => $tracking->build($scoped)]);
    }

    /**
     * Afficher le guichet d’enregistrement et d’encaissement direct de colis.
     */
    public function counterView(Request $request, GeneralSettings $settings, ParcelRouting $routing, ParcelZoneResolver $zones): \Symfony\Component\HttpFoundation\Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $usesCotonouFallback = $this->access->usesCotonouCounterFallback($actor);
        if (! $usesCotonouFallback) {
            $this->access->require($actor, 'parcels.intake');
        }

        $hubModels = ParcelHub::query()->active()->with(['agency', 'koraPoint', 'stop'])->get();
        $isPartner = $actor->isKoraPointUser();
        $counterHub = $hubModels->first(fn (ParcelHub $hub): bool => $usesCotonouFallback
            ? $this->access->isCotonouCounterHub($hub)
            : $actor->agency_id !== null
                && $hub->agency_id === $actor->agency_id
                && $hub->agency?->status === AgencyStatus::Active
                && $hub->isActive()
                && $hub->stop !== null
                && ($isPartner
                    ? $hub->kind === ParcelHub::KIND_PARTNER_POINT && $hub->koraPoint?->status === 'active'
                    : $hub->kind === ParcelHub::KIND_AGENCY));
        abort_unless($counterHub instanceof ParcelHub, 403, $usesCotonouFallback
            ? 'Aucun guichet Colis actif n’est configuré pour l’agence de Cotonou.'
            : 'Aucun guichet Colis actif n’est rattaché à votre compte ou agence.');

        $preregistration = null;
        $resumed = null;
        $preregistrationUuid = $request->query('preregistration');
        if ($preregistrationUuid !== null) {
            abort_unless($actor->agency_id === $counterHub->agency_id && $actor->can('parcels.intake'), 403);
            abort_unless(is_string($preregistrationUuid) && Str::isUuid($preregistrationUuid), 404);
            $resumed = Parcel::query()->whereIn('deposit_hub_id', $counterHub->versionIds())
                ->where('uuid', $preregistrationUuid)
                ->with(['destinationHub.agency', 'destinationHub.koraPoint', 'destinationHub.stop', 'depositHub.agency', 'depositHub.koraPoint', 'depositHub.stop'])
                ->firstOrFail();
            // The parcel keeps the locations it was created with, even if they have moved since.
            $counterHub = $resumed->depositHub ?? $counterHub;
            if ($resumed->destinationHub?->isReplaced() && $resumed->destinationHub->isActive()) {
                $hubModels = $hubModels->reject(fn (ParcelHub $hub): bool => $hub->id === $resumed->destinationHub->replaced_by_id)
                    ->push($resumed->destinationHub);
            }
        }

        $destinations = $hubModels->filter(fn (ParcelHub $hub): bool => ! $hub->is($counterHub)
            && $routing->isStructurallyRoutable($counterHub, $hub))
            ->values()
            ->map(fn (ParcelHub $hub): array => [
                'uuid' => $hub->uuid,
                'code' => 'HUB-'.strtoupper(substr($hub->uuid, 0, 4)),
                'name' => $hub->counter_label ?: ($hub->agency->name ?? $hub->displayName()),
                'city' => $hub->stop->city ?? $hub->agency->city ?? 'Ville inconnue',
                'country' => $hub->stop->country ?? $hub->agency->country ?? 'BJ',
                'supports_weighing' => $hub->supports_weighing,
                'address' => $hub->stop->name ?? $hub->address,
                'pricing_zone' => $counterHub->stop?->country === $hub->stop?->country
                    ? 'national'
                    : $zones->forCountries($counterHub->stop?->country, $hub->stop?->country)?->value,
            ]);

        if ($resumed !== null) {
            $parcel = $resumed;
            abort_unless(Gate::forUser($actor)->allows('resumeAtCounter', $parcel), 409, 'Ce pré-enregistrement ne peut plus être traité.');
            $destinationUuid = $parcel->destinationHub?->uuid;
            abort_unless($destinations->contains('uuid', $destinationUuid), 409, 'La destination de ce colis n’est plus disponible.');

            $preregistration = [
                'uuid' => $parcel->uuid,
                'reference' => $parcel->reference,
                'destination_hub_uuid' => $destinationUuid,
                'sender_name' => $parcel->sender_name,
                'sender_phone' => $parcel->sender_phone,
                'recipient_name' => $parcel->recipient_name,
                'recipient_phone' => $parcel->recipient_phone,
                'contents' => $parcel->contents,
                'weight_grams' => $parcel->weight_grams ?? $parcel->declared_grams,
                'declared_value' => $parcel->declared_value,
                'goods_category' => $parcel->goods_category,
                'is_out_of_gauge' => $parcel->is_out_of_gauge,
                'out_of_gauge_items' => $parcel->out_of_gauge_items ?? [],
            ];
        }

        $goodsCategories = ParcelGoodsCategoryRecord::query()
            ->where('active', true)
            ->orderBy('label')
            ->get(['code', 'label'])
            ->map(fn ($cat): array => ['code' => $cat->code, 'label' => $cat->label]);

        $session = CashSession::query()
            ->where('agent_id', $actor->id)
            ->where('agency_id', $counterHub->agency_id)
            ->whereDate('business_date', now()->toDateString())
            ->where('status', CashSessionStatus::Open)
            ->with(['cashRegister', 'ledgers' => fn ($query) => $query
                ->where('status', CashLedgerStatus::Open)
                ->with('agencyPaymentAccount')])
            ->first();

        $ledgers = $session === null ? collect() : $session->ledgers;
        $cash = $ledgers->first(fn (CashLedger $ledger): bool => $ledger->kind === CashLedgerKind::Cash);
        $accounts = $isPartner
            ? collect()
            : $ledgers
                ->filter(fn (CashLedger $ledger): bool => $ledger->kind === CashLedgerKind::MobileMoney
                    && $ledger->agencyPaymentAccount?->isActive())
                ->map(fn (CashLedger $ledger): array => [
                    'uuid' => $ledger->agencyPaymentAccount?->uuid,
                    'network' => $ledger->agencyPaymentAccount?->network?->value,
                    'label' => $ledger->agencyPaymentAccount?->label,
                    'opening_balance' => $ledger->opening_balance,
                ])->values();

        $canOpenCash = ! $isPartner && $session === null && Gate::forUser($actor)->allows('create', CashSession::class);
        $openingAccounts = $canOpenCash
            ? AgencyPaymentAccount::query()->where('agency_id', $actor->agency_id)
                ->where('status', 'active')->orderBy('network')->orderBy('label')->get()
                ->map(fn (AgencyPaymentAccount $account): array => [
                    'uuid' => $account->uuid,
                    'network' => $account->network->value,
                    'label' => $account->label,
                    'accountIdentifier' => str($account->account_identifier)->mask('•', 0, max(0, mb_strlen($account->account_identifier) - 4))->toString(),
                ])->values()
            : [];
        $cashRegisters = $canOpenCash
            ? CashRegister::query()->where('agency_id', $actor->agency_id)->where('kind', 'counter')->where('status', 'active')
                ->where(fn ($query) => $query->whereDoesntHave('authorizedUsers')
                    ->orWhereHas('authorizedUsers', fn ($users) => $users->whereKey($actor->getKey())))
                ->orderBy('code')->get(['uuid', 'code', 'label'])->map(fn (CashRegister $register): array => [
                    'uuid' => $register->uuid,
                    'code' => $register->code,
                    'label' => $register->label,
                ])->values()
            : [];

        $version = ParcelTariffVersion::effective();
        $outOfGaugeRules = $version instanceof ParcelTariffVersion
            ? $version->rules()->where('kind', 'out_of_gauge')->where('active', true)
                ->whereNotNull('amount_fcfa')->get()->groupBy('item_code')
            : collect();
        $outOfGaugeItems = ParcelOutOfGaugeItem::query()
            ->where('active', true)
            ->whereIn('code', $outOfGaugeRules->keys())
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get()
            ->map(function (ParcelOutOfGaugeItem $item) use ($outOfGaugeRules): array {
                $prices = ['national' => null, 'A' => null, 'B' => null, 'C' => null];
                foreach ($outOfGaugeRules->get($item->code, []) as $rule) {
                    if (is_string($rule->scope) && array_key_exists($rule->scope, $prices)) {
                        $prices[$rule->scope] = $rule->amount_fcfa;
                    }
                }

                return [
                    'code' => $item->code,
                    'label' => $item->label,
                    'family' => $item->family,
                    'handling_label' => $item->handling_label,
                    'requires_registration_number' => $item->requires_registration_number,
                    'requires_fuel_drained' => $item->requires_fuel_drained,
                    'prices' => $prices,
                ];
            })->values();

        $response = Inertia::render('parcel-guichet', [
            'preregistration' => $preregistration,
            'depositHub' => [
                'uuid' => $counterHub->uuid,
                'code' => 'HUB-'.strtoupper(substr($counterHub->uuid, 0, 4)),
                'name' => $counterHub->counter_label ?: ($counterHub->agency->name ?? $counterHub->displayName()),
                'city' => $counterHub->stop->city ?? $counterHub->agency->city ?? 'Cotonou',
                'country' => $counterHub->stop->country ?? $counterHub->agency->country ?? 'BJ',
                'agency_uuid' => $counterHub->agency?->uuid,
            ],
            'destinations' => $destinations,
            'goodsCategories' => $goodsCategories,
            'outOfGaugeItems' => $outOfGaugeItems,
            'tariffVersionNumber' => $version?->version_number,
            'cashSession' => [
                'is_open' => $isPartner || $session !== null,
                'can_open' => $canOpenCash,
                'cash_opening_balance' => $cash?->opening_balance,
                'cash_registers' => $cashRegisters,
                'opening_accounts' => $openingAccounts,
                'is_partner' => $isPartner,
                'cash_register' => $session?->cashRegister?->label,
                'payment_accounts' => $accounts,
            ],
            'highValueThresholdFcfa' => $version === null ? 300_000 : $version->high_value_threshold_fcfa,
            'canCollectPayment' => $actor->agency_id !== null,
            'isAgencyManager' => $actor->hasRole(SystemRole::AgencyManager->value),
            'currency' => $settings->currency,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Vente directe atomique au guichet (Intake + Inspect + Pay + Assign).
     *
     * @authenticated
     *
     * @response 201 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function directSale(DirectCounterSaleRequest $request, DirectCounterSaleAction $action): JsonResponse
    {
        $result = $action->execute($request->user(), $request->validated());

        return response()->json(['data' => $result], 201);
    }

    /**
     * Pré-enregistrer un colis au guichet.
     *
     * @authenticated
     *
     * @response 201 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function store(ParcelIntakeRequest $request, ParcelIntake $intake): JsonResponse
    {
        $locations = $intake->resolve($request->validated());
        $parcel = $intake->createForDeposit($locations['deposit'], $locations['destination'], $request->user(), $request->validated(), true);

        return (new ParcelResource($parcel))->response()->setStatusCode($parcel->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Preview the exact tariff breakdown before counter intake.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Le trajet Colis n’est pas disponible."}
     */
    public function quote(ParcelConfigurationRequest $request, ParcelPricing $pricing, ParcelRouting $routing): ParcelQuoteResource
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $usesCotonouFallback = $this->access->usesCotonouCounterFallback($actor);
        if (! $usesCotonouFallback) {
            $this->access->require($actor, 'parcels.intake');
        }

        $deposit = ParcelHub::query()->where('uuid', $request->validated('deposit_hub_uuid'))->firstOrFail();
        $destination = ParcelHub::query()->where('uuid', $request->validated('destination_hub_uuid'))->firstOrFail();
        if ($usesCotonouFallback) {
            abort_unless($this->access->isCotonouCounterHub($deposit), 403);
        } else {
            $this->access->atHub($actor, $deposit, 'parcels.intake');
        }

        $pricing->ensureLocationsOpen($deposit, $destination);
        $routing->assertOperationallyAvailable($deposit, $destination, $request->integer('weight_grams'));
        $quote = $pricing->calculate($deposit, $destination, $request->integer('weight_grams'), $request->validated());

        return new ParcelQuoteResource($quote);
    }

    /**
     * Lister les lieux de dépôt desservis pour une destination.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function depositLocations(Request $request, ParcelRouting $routing): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.intake');
        $data = $request->validate([
            'destination_hub_uuid' => ['required', 'uuid'],
        ]);

        $destination = ParcelHub::query()
            ->where('uuid', $data['destination_hub_uuid'])
            ->with('stop')
            ->firstOrFail();

        $hubs = $routing->activeRoutes(ParcelHub::query()->active()->with(['stop', 'agency', 'koraPoint'])->get())
            ->filter(fn (array $route): bool => $route['destination']->is($destination)
                && $this->access->canViewHub($request->user(), $route['origin']))
            ->pluck('origin')
            ->unique('id')
            ->values()
            ->map(fn (ParcelHub $hub): array => [
                'uuid' => $hub->uuid,
                'kind' => $hub->kind,
                'name' => $hub->stop?->name,
                'city' => $hub->stop?->city,
                'agency_uuid' => $hub->agency?->uuid,
                'kora_point_uuid' => $hub->koraPoint?->uuid,
            ]);

        return response()->json(['data' => $hubs]);
    }

    /**
     * Peser le colis et confirmer le devis ou enregistrer un refus.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     * @response 422 {"message":"Les données de cette opération sont invalides."}
     */
    public function inspect(ParcelIntakeRequest $request, Parcel $parcel, ParcelIntake $intake): ParcelResource
    {
        return new ParcelResource($intake->inspect($parcel, $request->user(), $request->validated()));
    }

    /**
     * Annuler une demande au guichet.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function cancel(Request $request, Parcel $parcel, ParcelIntake $intake): ParcelResource
    {
        return new ParcelResource($intake->cancel($parcel, $request->user(), true));
    }

    /**
     * Lister les moyens d’encaissement disponibles au guichet du hub de dépôt.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Le colis n’a pas de hub de dépôt exploitable."}
     */
    public function paymentOptions(Request $request, Parcel $parcel): JsonResponse
    {
        $parcel->loadMissing('depositHub.agency');
        $hub = $parcel->depositHub;
        abort_if($hub === null, 409, __('parcels.parcel_no_deposit_hub'));
        $this->access->atHub($request->user(), $hub, 'parcels.intake');
        $session = CashSession::query()
            ->where('agent_id', $request->user()->id)
            ->where('agency_id', $hub->agency_id)
            ->whereDate('business_date', now()->toDateString())
            ->where('status', CashSessionStatus::Open)
            ->with(['cashRegister', 'ledgers' => fn ($query) => $query
                ->where('status', CashLedgerStatus::Open)
                ->with('agencyPaymentAccount')])
            ->first();
        $isPartner = $request->user()->isKoraPointUser();
        $ledgers = $session === null ? collect() : $session->ledgers;
        $cash = $ledgers->first(fn (CashLedger $ledger): bool => $ledger->kind === CashLedgerKind::Cash);
        $accounts = $isPartner
            ? collect()
            : $ledgers
                ->filter(fn (CashLedger $ledger): bool => $ledger->kind === CashLedgerKind::MobileMoney
                    && $ledger->agencyPaymentAccount?->isActive())
                ->map(fn (CashLedger $ledger): array => [
                    'uuid' => $ledger->agencyPaymentAccount?->uuid,
                    'network' => $ledger->agencyPaymentAccount?->network?->value,
                    'label' => $ledger->agencyPaymentAccount?->label,
                ])->values();

        return response()->json(['data' => [
            'agency' => $hub->agency === null ? null : ['uuid' => $hub->agency->uuid, 'name' => $hub->agency->name],
            'hub' => ['uuid' => $hub->uuid, 'kind' => $hub->kind, 'name' => $hub->stop?->name],
            'currency' => app(GeneralSettings::class)->currency,
            'is_partner' => $isPartner,
            'cash_session' => $session === null ? null : [
                'uuid' => $session->uuid,
                'opened_at' => $session->opened_at?->toIso8601String(),
                'cash_register' => $session->cashRegister?->label,
            ],
            'methods' => [
                ['code' => 'cash', 'label' => 'Espèces', 'available' => $isPartner || $cash !== null],
                ['code' => 'mobile_money', 'label' => 'Mobile Money', 'available' => $isPartner || $accounts->isNotEmpty(), 'accounts' => $accounts],
            ],
        ]]);
    }

    /**
     * Encaisser un devis définitif au guichet.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Le montant doit correspondre au dernier devis pesé ou un paiement est en cours."}
     * @response 422 {"message":"Les données de cette opération sont invalides."}
     */
    public function pay(ParcelPaymentRequest $request, Parcel $parcel, ParcelPayments $payments): PaymentResource
    {
        return new PaymentResource($payments->pay($parcel, $request->user(), $request->validated(), true));
    }

    /**
     * Valider le colis au hub d’origine.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function ready(Request $request, Parcel $parcel): ParcelResource
    {
        return new ParcelResource($this->transport->ready($parcel, $request->user()));
    }

    /**
     * Lister les départs Bus compatibles pour l’affectation d’un colis.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Le colis n’est pas prêt ou sa charge n’est pas réglée."}
     */
    public function assignmentOptions(Request $request, Parcel $parcel): JsonResponse
    {
        return response()->json(['data' => $this->transport->assignmentOptions($parcel, $request->user())]);
    }

    /**
     * Confirmer l’itinéraire Colis choisi, avec réservation atomique des tronçons.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Capacité de soute insuffisante ou hubs incompatibles avec le départ."}
     */
    public function assign(ParcelOperationRequest $request, Parcel $parcel): ParcelResource
    {
        $departureUuids = $request->validated('departure_uuids') ?? [$request->validated('departure_uuid')];

        return new ParcelResource($this->transport->assign($parcel, $departureUuids, $request->user()));
    }

    /**
     * Corriger la garde par déchargement au hub d’origine.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function correction(ParcelOperationRequest $request, Parcel $parcel): ParcelResource
    {
        return new ParcelResource($this->transport->unloadAtOrigin($parcel, $request->user(), $request->validated('reason')));
    }

    /**
     * Lire le manifeste de soute d’un départ.
     *
     * Liste les colis affectés au départ, dans l’ordre des arrêts. Ne contient
     * aucune donnée personnelle (ni nom, ni téléphone, ni code de retrait).
     *
     * @authenticated
     *
     * @header X-Terminal-Serial P501-CURL-01
     *
     * @urlParam departure_uuid string required UUID public du départ. Example: ab68ffbd-8eba-4e1c-97fd-e28169199899
     *
     * @response 200 scenario="Un colis à charger" {"data":{"departure":{"uuid":"ab68ffbd-8eba-4e1c-97fd-e28169199899","line_code":"COT-PKO","line_name":"Cotonou - Parakou","bus_registration":"BT-1234-RB","departure_date":"2026-12-22","departure_time":"12:00","status":"boarding","origin_stop":"Cotonou","destination_stop":"Parakou"},"stops":[{"sequence":1,"uuid":"1f5abe52-12db-4f6c-9fff-53b57af809e6","name":"Cotonou","city":"Cotonou"},{"sequence":2,"uuid":"375ffeaf-d760-47dc-9947-7ad6363397bb","name":"Parakou","city":"Parakou"}],"summary":{"parcels":1,"weight_grams":3000,"loaded":0,"unloaded":0},"parcels":[{"sequence":1,"reference":"KC-20261222-38616","weight_grams":3000,"status":"assigned","origin_stop_uuid":"1f5abe52-12db-4f6c-9fff-53b57af809e6","origin_stop":"Cotonou","destination_stop_uuid":"375ffeaf-d760-47dc-9947-7ad6363397bb","destination_stop":"Parakou","load_stop_uuid":"1f5abe52-12db-4f6c-9fff-53b57af809e6","load_stop":"Cotonou","unload_stop_uuid":"375ffeaf-d760-47dc-9947-7ad6363397bb","unload_stop":"Parakou","loaded_at":null,"unloaded_at":null,"qr_payload":"https://staging.koraexpress.app/api/v1/parcels/tracking/KC-20261222-38616"}],"version":"ea60e28b3884cb40d41dcb74a3f117165df676bc53a5ae5929fe6a1449b6c72b","generated_at":"2026-12-22T09:00:00+00:00"}}
     * @response 401 scenario="Session terminal fermée" {"error":{"code":"session_not_opened","message":"Aucune session OPS n’est ouverte pour ce terminal. Ouvrez une session.","action":"open_session"}}
     * @response 403 scenario="Départ non affecté" {"message":"Ce départ ne vous est pas affecté.","error":{"code":"departure_not_assigned","message":"Ce départ ne vous est pas affecté."}}
     */
    public function manifest(Request $request, Departure $departure, CrewDepartureScope $crew): JsonResponse
    {
        $this->manifest->authorize($request->user(), $departure, $crew);

        return response()->json(['data' => $this->manifest->build($departure)]);
    }

    /**
     * Enregistrer un scan de soute en ligne.
     *
     * Charge ou décharge un colis affecté au départ. Rejouer la même opération
     * (même `operation_uuid`, mêmes valeurs) renvoie le statut actuel du colis sans créer de nouvel événement.
     * Limité à 60 scans par minute et par utilisateur.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial P501-CURL-01
     *
     * @urlParam departure_uuid string required UUID public du départ. Example: ab68ffbd-8eba-4e1c-97fd-e28169199899
     *
     * @response 200 scenario="Colis chargé" {"data":{"reference":"KC-20261222-38616","status":"loaded"}}
     * @response 401 scenario="Session terminal fermée" {"error":{"code":"session_not_opened","message":"Aucune session OPS n’est ouverte pour ce terminal. Ouvrez une session.","action":"open_session"}}
     * @response 403 scenario="Départ non affecté" {"message":"Ce départ ne vous est pas affecté.","error":{"code":"departure_not_assigned","message":"Ce départ ne vous est pas affecté."}}
     * @response 404 scenario="Colis inconnu" {"message":"Colis introuvable.","error":{"code":"parcel_unknown","message":"Colis introuvable."}}
     * @response 409 scenario="Colis déjà chargé" {"message":"Ce colis est déjà chargé sur ce départ.","error":{"code":"parcel_already_loaded","message":"Ce colis est déjà chargé sur ce départ."}}
     * @response 422 scenario="Corps invalide" {"message":"Le format du champ Référence est invalide.","errors":{"reference":["Le format du champ Référence est invalide."]}}
     * @response 429 scenario="Trop de scans" {"message":"Trop de tentatives. Réessayez dans un instant."}
     */
    public function scan(ParcelOperationRequest $request, Departure $departure): JsonResponse
    {
        $terminal = $request->attributes->get('terminal');
        abort_unless($terminal instanceof TerminalP501, 403);
        $parcel = $this->transport->scan($departure, $request->user(), $terminal, $request->validated('reference'),
            $request->validated('stop_uuid'), $request->validated('direction') === 'load',
            CarbonImmutable::parse($request->validated('observed_at')), $request->validated('operation_uuid'));

        return response()->json(['data' => ['reference' => $parcel->reference, 'status' => $parcel->status]]);
    }

    /**
     * Confirmer la réception au hub et émettre le code de retrait.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function receive(Request $request, Parcel $parcel): ParcelResource
    {
        return new ParcelResource($this->handoff->receive($parcel, $request->user()));
    }

    /**
     * Révoquer et renouveler le code de retrait.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     */
    public function reissue(Request $request, Parcel $parcel): ParcelResource
    {
        return new ParcelResource($this->handoff->reissue($parcel, $request->user()));
    }

    /**
     * Remettre le colis contre un code ou une vérification autorisée.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     * @response 422 {"message":"Les données de cette opération sont invalides."}
     * @response 429 {"message":"Nombre maximal d’essais de retrait atteint."}
     */
    public function release(ParcelOperationRequest $request, Parcel $parcel): ParcelResource
    {
        return new ParcelResource($this->handoff->release($parcel, $request->user(), $request->validated()));
    }

    /**
     * Préparer l’encaissement du retour.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function returnCharge(Request $request, Parcel $parcel): ParcelResource
    {
        $this->handoff->prepareReturnCharge($parcel, $request->user());

        return new ParcelResource($parcel->refresh());
    }

    /**
     * Récupérer les données ESC/POS de l’étiquette ou du reçu.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function documents(ParcelOperationRequest $request, Parcel $parcel, ParcelDocuments $documents): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $kind = $request->validated('kind') ?? 'label';
        if ($kind === 'handoff_proof') {
            return response()->json(['data' => $documents->handoffProof($parcel, $request->user())]);
        }
        $hub = $kind === 'label' ? ($parcel->custodyHub ?? $parcel->depositHub) : $parcel->depositHub;
        $this->access->atHub($request->user(), $hub, 'parcels.intake');
        $terminal = $request->attributes->get('terminal');

        return response()->json(['data' => $documents->render($parcel, $kind, $request->user(), $terminal instanceof TerminalP501 ? $terminal : null)]);
    }

    public function notifyRecipient(Request $request, Parcel $parcel, ParcelNotifications $notifications): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $hub = $parcel->depositHub;
        abort_if($hub === null, 409, __('parcels.parcel_no_deposit_hub'));
        $this->access->atHub($request->user(), $hub, 'parcels.intake');
        abort_unless(filled($parcel->reference)
            && in_array($parcel->status, [ParcelStatus::Registered, ParcelStatus::Ready, ParcelStatus::Assigned, ParcelStatus::Loaded, ParcelStatus::InTransit, ParcelStatus::Arrived, ParcelStatus::Available], true)
            && $parcel->charges()->where('return_leg', false)->whereNotNull('settled_payment_id')->exists(),
            409, 'La notification de dépôt est disponible après l’enregistrement et le paiement du colis.');

        $message = $notifications->notifyRecipient($parcel);

        return response()->json(['data' => [
            'status' => $message->completed_at === null ? 'queued' : 'sent',
        ]], $message->completed_at === null ? 202 : 200);
    }

    /**
     * Consulter le reçu Colis et son état fiscal.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Le reçu n’est pas encore disponible."}
     */
    public function receipt(Request $request, Parcel $parcel, ParcelReceipts $receipts): JsonResponse
    {
        $this->authorizeReceipt($request->user(), $parcel);
        $kind = $request->query('kind', 'receipt');
        abort_unless(in_array($kind, ['receipt', 'return_receipt'], true), 422);

        return response()->json(['data' => $receipts->build($parcel, (string) $kind)]);
    }

    public function thermalReceipt(Request $request, Parcel $parcel, ParcelReceipts $receipts, DocumentBrandingService $branding, GenerateTicketQrCodeAction $qrCode): Response
    {
        $this->authorizeReceipt($request->user(), $parcel);
        $kind = $request->query('kind', 'receipt');
        abort_unless(in_array($kind, ['receipt', 'return_receipt'], true), 422);
        $receipt = $receipts->buildThermal($parcel, (string) $kind);
        $fiscalPayload = $receipt['fiscal']['qr_payload'];

        return response()->view('parcels.receipt-thermal', [
            'company' => $branding->company(),
            'logoDataUri' => $branding->logoDataUri('kora-logo-invoice.png'),
            'receipt' => $receipt,
            'qrSvg' => filled($fiscalPayload) ? $qrCode->execute($fiscalPayload, 220) : null,
            'autoPrint' => $request->boolean('print'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function authorizeReceipt(User $actor, Parcel $parcel): void
    {
        $this->access->operations($actor)->findOrFail($parcel->id);
        $hub = $parcel->depositHub;
        abort_if($hub === null, 409, __('parcels.parcel_no_deposit_hub'));
        $this->access->atHub($actor, $hub, 'parcels.intake');
    }

    /**
     * Relancer la fiscalisation d’une facture Colis en erreur.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour le rapprochement."}
     */
    public function retryFiscalization(Request $request, Parcel $parcel): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $this->access->require($request->user(), 'parcels.finance');
        $invoices = FiscalInvoice::query()
            ->whereIn('parcel_charge_id', $parcel->charges()->pluck('id'))
            ->where('document_kind', FiscalInvoiceDocumentKind::Sale)
            ->whereIn('status', [FiscalInvoiceStatus::Pending, FiscalInvoiceStatus::Failed])
            ->get();
        $invoices->each(fn (FiscalInvoice $invoice) => FiscalizeParcelInvoiceJob::dispatch($invoice->id)->afterCommit());

        return response()->json(['data' => [
            'dispatched' => $invoices->count(),
            'invoices' => $invoices->map(fn (FiscalInvoice $invoice): array => [
                'uuid' => $invoice->uuid,
                'status' => $invoice->status->value,
            ])->values(),
        ]]);
    }

    /**
     * Journaliser le résultat d’une impression sur le P501.
     *
     * @authenticated
     *
     * @response 204
     * @response 409 {"message":"Le résultat de l’impression a déjà été enregistré."}
     */
    public function printResult(ParcelOperationRequest $request, Parcel $parcel, ParcelDocuments $documents): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        abort_unless(
            $request->user()->can('parcels.intake') || $request->user()->can('parcels.handoff'),
            403,
        );
        $terminal = $request->attributes->get('terminal');
        abort_unless($terminal instanceof TerminalP501, 403);
        $documents->recordResult($parcel, $terminal, $request->user(), $request->validated('print_job_uuid'), $request->validated('outcome'));

        return response()->json(null, 204);
    }

    /**
     * Ouvrir un dossier d’incident, bloquant par défaut.
     *
     * @authenticated
     *
     * @bodyParam kind string required Nature de l’incident. Example: custody_discrepancy
     * @bodyParam description string required Constat factuel. Example: Colis introuvable au débarquement
     * @bodyParam blocking boolean Qualification OPS. Example: true
     * @bodyParam idempotency_key string UUID optionnel pour rejouer l’ouverture sans doublon. Example: 00000000-0000-4000-8000-000000000098
     *
     * @response 200 {"data":{"uuid":"00000000-0000-4000-8000-000000000030","blocking":true}}
     * @response 201 {"data":{"uuid":"00000000-0000-4000-8000-000000000030","blocking":true}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     * @response 422 {"message":"Les données de cette opération sont invalides."}
     */
    public function incident(ParcelOperationRequest $request, Parcel $parcel, ParcelNotifications $notifications): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        abort_unless(
            $request->user()->can('parcels.intake')
            || $request->user()->can('parcels.assign')
            || $request->user()->can('parcels.handoff'),
            403,
        );
        $data = $request->validated();
        $blocking = (bool) ($data['blocking'] ?? true);
        $idempotencyKey = $data['idempotency_key'] ?? null;
        unset($data['blocking'], $data['idempotency_key']);

        return DB::transaction(function () use ($request, $parcel, $notifications, $data, $blocking, $idempotencyKey): JsonResponse {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            abort_if($parcel->reference === null || $parcel->status === ParcelStatus::Withdrawn || $parcel->return_handed_over_at !== null, 409);

            if ($idempotencyKey !== null) {
                $existing = $parcel->incidents()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    abort_unless(
                        $existing->blocking === $blocking
                        && $existing->kind === $data['kind']
                        && $existing->description === $data['description'],
                        409,
                        __('parcels.incident_idempotency_conflict'),
                    );

                    return response()->json(['data' => ['uuid' => $existing->uuid, 'blocking' => $blocking]], 200);
                }
            }

            $incident = $parcel->incidents()->create($data + [
                'blocking' => $blocking,
                'opened_by_id' => $request->user()->id,
                'idempotency_key' => $idempotencyKey,
            ]);
            $parcel->record('incident_opened', $request->user(), $parcel->custodyHub, details: [
                'incident_uuid' => $incident->uuid,
                'kind' => $incident->kind,
                'blocking' => $blocking,
            ]);
            $notifications->incident($parcel, $incident->uuid, $blocking);

            return response()->json(['data' => ['uuid' => $incident->uuid, 'blocking' => $blocking]], 201);
        });
    }

    /**
     * Résoudre le dossier d’incident avec motif et responsable.
     *
     * @authenticated
     *
     * @bodyParam reason string required Motif de résolution. Example: Colis retrouvé et remis en custody
     *
     * @response 204
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 {"message":"Ressource introuvable."}
     */
    public function resolveIncident(ParcelOperationRequest $request, Parcel $parcel, ParcelIncident $incident): JsonResponse
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $this->access->require($request->user(), 'parcels.override');
        $reason = $request->validated('reason');

        DB::transaction(function () use ($request, $parcel, $incident, $reason): void {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            $incident = $parcel->incidents()->whereNull('resolved_at')->findOrFail($incident->id);
            $incident->update([
                'resolved_at' => now(),
                'resolved_by_id' => $request->user()->id,
                'resolution_reason' => $reason,
            ]);
            $parcel->record('incident_resolved', $request->user(), $parcel->custodyHub, details: [
                'incident_uuid' => $incident->uuid,
                'blocking' => $incident->blocking,
                'reason' => $reason,
            ]);
        });

        return response()->json(null, 204);
    }

    /**
     * Lister les dossiers d’incident d’un colis avec leur chronologie.
     *
     * @authenticated
     *
     * @response 200 {"data":[]}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 {"message":"Ressource introuvable."}
     */
    public function incidents(Request $request, Parcel $parcel): AnonymousResourceCollection
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $incidents = $parcel->incidents()
            ->with(['openedBy', 'resolvedBy', 'parcel.events.actor'])
            ->latest('id')
            ->paginate(25);

        return ParcelIncidentResource::collection($incidents);
    }

    /**
     * Consulter un dossier d’incident avec qui a ouvert, résolu et pourquoi.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 {"message":"Ressource introuvable."}
     */
    public function showIncident(Request $request, Parcel $parcel, ParcelIncident $incident): ParcelIncidentResource
    {
        $this->access->operations($request->user())->findOrFail($parcel->id);
        $incident = $parcel->incidents()
            ->with(['openedBy', 'resolvedBy', 'parcel.events.actor'])
            ->whereKey($incident->id)
            ->firstOrFail();

        return new ParcelIncidentResource($incident);
    }

    /**
     * Consulter les encaissements et les rapprochements d’un dossier Colis.
     *
     * @authenticated
     *
     * @response 200 {"data":[]}
     * @response 403 {"message":"Droits insuffisants pour le rapprochement."}
     */
    public function payments(Request $request, Parcel $parcel): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.finance');
        $payments = $parcel->payments()->with('refunds')->latest('payments.id')->get();
        $invoices = FiscalInvoice::query()
            ->whereIn('parcel_charge_id', $parcel->charges()->pluck('id'))
            ->with(['payment', 'syncAttempts'])
            ->latest('id')->get();

        return response()->json(['data' => [
            'payments' => $payments->map(fn (Payment $payment): array => [
                'uuid' => $payment->uuid,
                'status' => $payment->status->value,
                'method' => $payment->method?->value,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'provider' => $payment->provider,
                'provider_reference' => $payment->provider_reference,
                'confirmed_at' => $payment->confirmed_at?->toIso8601String(),
                'reconciliation_required' => $payment->failure_code === 'parcel_reconciliation_required',
                'refunds' => $payment->refunds->map(fn (PaymentRefund $refund): array => [
                    'uuid' => $refund->uuid, 'status' => $refund->status->value, 'amount' => $refund->amount,
                ]),
            ])->values(),
            'invoices' => $invoices->map(fn (FiscalInvoice $invoice): array => [
                'uuid' => $invoice->uuid,
                'payment_uuid' => $invoice->payment?->uuid,
                'reference' => $invoice->kora_reference,
                'status' => $invoice->status->value,
                'net' => $invoice->total_without_tax,
                'tax' => $invoice->total_tax,
                'total' => $invoice->total_with_tax,
                'fiscalized_at' => $invoice->fiscalized_at?->toIso8601String(),
            ])->values(),
            'attempts' => $invoices->flatMap(fn (FiscalInvoice $invoice) => $invoice->syncAttempts->map(fn (FiscalSyncAttempt $attempt): array => [
                'invoice_uuid' => $invoice->uuid,
                'operation' => $attempt->operation,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status,
                'response_code' => $attempt->response_code,
                'error_code' => $attempt->error_code,
                'attempted_at' => $attempt->attempted_at->toIso8601String(),
                'completed_at' => $attempt->completed_at?->toIso8601String(),
            ]))->values(),
            'reconciliations' => $payments
                ->filter(fn (Payment $payment): bool => $payment->failure_code === 'parcel_reconciliation_required')
                ->map(fn (Payment $payment): array => [
                    'payment_uuid' => $payment->uuid,
                    'reason_code' => 'duplicate_or_late_confirmation',
                    'detected_at' => $payment->updated_at->toIso8601String(),
                ])->values(),
        ]]);
    }

    /**
     * Autoriser une restitution Colis.
     *
     * @authenticated
     *
     * @response 201 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function authorizeRefund(ParcelOperationRequest $request, Parcel $parcel, ParcelFinance $finance): JsonResponse
    {
        $payment = Payment::query()->where('uuid', $request->validated('payment_uuid'))->firstOrFail();
        $refund = $finance->authorizeRefund($parcel, $payment, $request->user(), $request->integer('amount'),
            $request->validated('reason'), $request->validated('idempotency_key'));

        return response()->json(['data' => ['uuid' => $refund->uuid, 'status' => $refund->status->value]], 201);
    }

    /**
     * Enregistrer l’exécution de la restitution.
     *
     * @authenticated
     *
     * @response 200 {"data":{}}
     * @response 403 {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     */
    public function completeRefund(ParcelOperationRequest $request, Parcel $parcel, PaymentRefund $refund, ParcelFinance $finance): JsonResponse
    {
        $refund = $finance->completeRefund($parcel, $refund, $request->user(), $request->validated('proof'), $request->validated('cash_ledger_uuid'));

        return response()->json(['data' => ['uuid' => $refund->uuid, 'status' => $refund->status->value]]);
    }
}
