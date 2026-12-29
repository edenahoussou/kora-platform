<?php

namespace App\Modules\Parcels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Parcels\Actions\GenerateParcelLabelPdfAction;
use App\Modules\Parcels\Actions\GenerateParcelReceiptPdfAction;
use App\Modules\Parcels\Http\Requests\ParcelDocumentRequest;
use App\Modules\Parcels\Http\Requests\ParcelIntakeRequest;
use App\Modules\Parcels\Http\Requests\ParcelOperationRequest;
use App\Modules\Parcels\Http\Requests\ParcelPaymentRequest;
use App\Modules\Parcels\Http\Resources\ParcelPublicTrackingResource;
use App\Modules\Parcels\Http\Resources\ParcelQuoteResource;
use App\Modules\Parcels\Http\Resources\ParcelResource;
use App\Modules\Parcels\Models\Parcel;
use App\Modules\Parcels\Models\ParcelGoodsCategoryRecord;
use App\Modules\Parcels\Models\ParcelHub;
use App\Modules\Parcels\Models\ParcelOutOfGaugeItem;
use App\Modules\Parcels\Services\ParcelAccess;
use App\Modules\Parcels\Services\ParcelDocuments;
use App\Modules\Parcels\Services\ParcelIntake;
use App\Modules\Parcels\Services\ParcelLabelDocument;
use App\Modules\Parcels\Services\ParcelNotifications;
use App\Modules\Parcels\Services\ParcelPayments;
use App\Modules\Parcels\Services\ParcelPricing;
use App\Modules\Parcels\Services\ParcelReceipts;
use App\Modules\Parcels\Services\ParcelRouting;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\PaymentManager;
use App\Modules\Settings\Settings\GeneralSettings;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** @group KORA App Colis */
class ParcelController extends Controller
{
    public function __construct(private ParcelAccess $access, private ParcelPricing $pricing, private ParcelIntake $intake) {}

    /**
     * Liste les trajets ouverts entre deux lieux de dépôt actifs.
     * Point d’entrée public du parcours d’envoi : les UUID retournés alimentent le devis et le pré-enregistrement.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Trajets desservis par un départ programmé" {"data":[{"origin":{"uuid":"00000000-0000-4000-8000-000000000002","city":"Cotonou","name":"Cotonou · Dantokpa","counter_label":"Guichet Dantokpa","address":"Marché Dantokpa, Cotonou","phone":"+22901000000","hours":{"weekday":"08:00 - 18:00","weekend":"09:00 - 14:00"}},"destination":{"uuid":"00000000-0000-4000-8000-000000000003","city":"Porto-Novo","name":"Porto-Novo · Gare centrale","counter_label":"Guichet Gare centrale","address":"Gare centrale, Porto-Novo","phone":"+22901000001","hours":{"weekday":"08:00 - 18:00","weekend":null}},"international":false}],"meta":{"goods_categories":[{"code":"personal_goods","label":"Effets personnels"}],"out_of_gauge_items":[{"code":"VELO","label":"Vélo","requires_registration_number":false,"requires_fuel_drained":false}]}}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data[].international boolean International routes require a positive declared value and a goods category.
     * @responseField meta.goods_categories array Active customs categories shared by all routes.
     * @responseField meta.out_of_gauge_items array Active items and their declaration requirements. Pricing depends on the selected route.
     * @responseField data[].origin.uuid string UUID public du lieu de dépôt, à renvoyer dans deposit_hub_uuid.
     * @responseField data[].origin.city string Ville du lieu de dépôt.
     * @responseField data[].origin.name string Nom affiché du lieu de dépôt.
     * @responseField data[].origin.counter_label string Libellé du guichet physique. Null si non renseigné.
     * @responseField data[].origin.address string Adresse publique du lieu. Null si non renseignée.
     * @responseField data[].origin.phone string Téléphone public du lieu. Null si non renseigné.
     * @responseField data[].origin.hours.weekday string Horaires en semaine. Null si non renseignés.
     * @responseField data[].origin.hours.weekend string Horaires le week-end. Null si non renseignés.
     * @responseField data[].destination object Lieu de destination, même structure que origin.
     */
    public function availableRoutes(ParcelRouting $routing): JsonResponse
    {
        $routes = $routing->activeRoutes(ParcelHub::query()->active()->with(['stop', 'koraPoint'])->get());

        return response()->json([
            'data' => $routes->map(fn (array $route): array => [
                'origin' => $route['origin']->publicProfile(),
                'destination' => $route['destination']->publicProfile(),
                'international' => strtoupper(trim((string) $route['origin']->stop?->country)) !== strtoupper(trim((string) $route['destination']->stop?->country)),
            ]),
            'meta' => [
                'goods_categories' => ParcelGoodsCategoryRecord::query()->where('active', true)->orderBy('label')
                    ->get(['code', 'label'])->map(fn (ParcelGoodsCategoryRecord $category): array => $category->only(['code', 'label'])),
                'out_of_gauge_items' => ParcelOutOfGaugeItem::query()->where('active', true)->orderBy('sort_order')->orderBy('code')
                    ->get(['code', 'label', 'requires_registration_number', 'requires_fuel_drained'])
                    ->map(fn (ParcelOutOfGaugeItem $item): array => $item->only(['code', 'label', 'requires_registration_number', 'requires_fuel_drained'])),
            ],
        ]);
    }

    /**
     * Estime le prix TTC à partir des lieux et du poids déclaré, avant dépôt.
     * Le calcul est autoritatif côté serveur : le client ne doit jamais envoyer un montant.
     *
     * @unauthenticated
     *
     * @response 200 scenario="Devis TTC calculé côté serveur" {"data":{"estimated":true,"tariff_uuid":"00000000-0000-4000-8000-000000000004","tariff_version":2,"components":{"transport":1500,"value_surcharge":0,"customs_provision":0},"approval_required":false,"out_of_gauge_items":[],"weight_grams":5000,"total":1500,"net":1271,"tax":229,"currency":"XOF"}}
     * @response 409 scenario="Aucune grille tarifaire publiée ou trajet fermé" {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     * @response 422 scenario="Trajet ou poids invalide" {"message":"Les données de cette opération sont invalides."}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data.estimated boolean Toujours vrai : le montant est une estimation autoritative du serveur, avant pesée.
     * @responseField data.weight_grams integer Poids déclaré retenu pour le calcul, en grammes.
     * @responseField data.total integer Montant total TTC à régler, en devise du trajet.
     * @responseField data.net integer|null Net amount, null while customs allocation is pending.
     * @responseField data.tax integer|null Tax amount, null while customs allocation is pending.
     * @responseField data.currency string Code devise ISO du trajet (ex. XOF).
     */
    public function quote(ParcelIntakeRequest $request): JsonResponse
    {
        $locations = $this->intake->resolve($request->validated());
        $origin = $locations['deposit'];
        $destination = $locations['destination'];
        $this->pricing->ensureLocationsOpen($origin, $destination);
        app(ParcelRouting::class)->assertOperationallyAvailable($origin, $destination, $request->integer('weight_grams'));
        $quote = $this->pricing->calculate($origin, $destination, $request->integer('weight_grams'), $request->validated());

        return (new ParcelQuoteResource($quote))->response();
    }

    /**
     * Pré-enregistre un envoi au guichet (dépôt direct uniquement).
     * `idempotency_key` est obligatoire : rejouer la même clé avec le même contenu renvoie le même colis (200), sans doublon.
     * La référence logistique et le code de retrait ne sont pas exposés avant inspection et paiement.
     *
     * @authenticated
     *
     * @bodyParam declared_value integer Valeur déclarée des biens, en francs CFA entiers (base d’indemnisation). Example: 75000
     * @bodyParam goods_category string Nature des biens déclarée : staple_food, personal_goods ou electronics_valuables. Example: personal_goods
     * @bodyParam is_out_of_gauge boolean Vrai pour un envoi hors gabarit, facturé à la pièce. Example: false
     * @bodyParam out_of_gauge_item string Désignation de l’objet hors gabarit, obligatoire quand is_out_of_gauge est vrai. Example: Vélo
     *
     * @response 201 scenario="Pré-enregistrement créé" {"data":{"uuid":"00000000-0000-4000-8000-000000000010","reference":null,"tracking_url":null,"qr_payload":null,"status":"preregistered","origin":"Cotonou","destination":"Porto-Novo","recipient_name":"Destinataire Exemple","weight_grams":null,"declared_grams":5000,"declared_value":null,"goods_category":null,"pricing_zone":null,"out_of_gauge":{"is_out_of_gauge":false,"item":null},"inspection_state":"pending_inspection","can_pay":false,"expires_at":"2026-11-22T10:00:00+01:00","timeline":[]}}
     * @response 200 scenario="Rejeu idempotent : colis existant renvoyé" {"data":{"uuid":"00000000-0000-4000-8000-000000000010","reference":null,"status":"preregistered","origin":"Cotonou","destination":"Porto-Novo","declared_grams":5000,"inspection_state":"pending_inspection","can_pay":false,"timeline":[]}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 409 scenario="Trajet ou état de colis incompatible" {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     * @response 422 scenario="Données de pré-enregistrement invalides" {"message":"Les données de cette opération sont invalides."}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data.uuid string UUID public du colis, à utiliser pour le détail, le paiement et le partage.
     * @responseField data.reference string Référence logistique publique. Null tant que l’inspection et le paiement ne sont pas réglés.
     * @responseField data.tracking_url string URL de suivi public. Null avant émission de la référence.
     * @responseField data.qr_payload string Contenu du QR d’étiquette. Null avant émission de la référence.
     * @responseField data.status string Statut métier du colis (preregistered au dépôt).
     * @responseField data.origin string Ville du hub de départ.
     * @responseField data.destination string Ville du hub d’arrivée.
     * @responseField data.recipient_name string Nom du destinataire, tel que saisi au guichet.
     * @responseField data.weight_grams integer Poids constaté après pesée. Null avant inspection.
     * @responseField data.declared_grams integer Poids déclaré par l’expéditeur, en grammes.
     * @responseField data.declared_value integer Valeur déclarée des biens en francs CFA. Null si non renseignée ; sert de plafond d’indemnisation.
     * @responseField data.goods_category string Nature déclarée des biens (staple_food, personal_goods, electronics_valuables). Null si non renseignée.
     * @responseField data.pricing_zone string Bande de distance du trajet (A, B ou C). Null pour un envoi national ou hors gabarit.
     * @responseField data.out_of_gauge object Bloc hors gabarit : is_out_of_gauge (booléen) et item (désignation de l’objet).
     * @responseField data.inspection_state string État de l’inspection physique (pending_inspection, accepted, refused…).
     * @responseField data.can_pay boolean Vrai lorsque le colis est pesé, accepté et payable.
     * @responseField data.expires_at string Échéance du pré-enregistrement. Passé ce délai, le colis n’est plus payable.
     * @responseField data.timeline[].kind string Type de jalon enregistré (registered, cancelled…).
     * @responseField data.timeline[].observed_at string Horodatage du jalon, avec fuseau du pays.
     */
    public function store(ParcelIntakeRequest $request): JsonResponse
    {
        $locations = $this->intake->resolve($request->validated());
        $parcel = $this->intake->createForDeposit($locations['deposit'], $locations['destination'], $request->user(), $request->validated(), false);

        return (new ParcelResource($parcel))->response()->setStatusCode($parcel->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Liste paginée (25 par page) des colis où l’utilisateur est expéditeur ou destinataire vérifié.
     * Les données personnelles du destinataire ne sont visibles qu’après vérification du téléphone actuel par OTP consommé.
     * Seuls des UUID et références publiques sont exposés.
     *
     * @authenticated
     *
     * @response 200 scenario="Page des colis accessibles au titulaire ou destinataire vérifié" {"data":[{"uuid":"00000000-0000-4000-8000-000000000010","reference":"KC-20261119-95262","tracking_url":"https://staging.koraexpress.app/api/v1/parcels/tracking/KC-20261119-95262","status":"weighed","direction":"outgoing","origin":"Cotonou","destination":"Parakou","recipient_name":"Destinataire privé","weight_grams":5000,"can_pay":false,"can_receipt":false,"line_name":null,"last_seen_city":"Cotonou","timeline":[{"kind":"weighed","observed_at":"2026-11-20T09:15:00+01:00","city":"Cotonou"}],"active_payment":null}],"links":{"first":"https://staging.koraexpress.app/api/v1/parcels?page=1","last":null,"prev":null,"next":null},"meta":{"current_page":1,"per_page":25,"total":1}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     *
     * @responseField data.*.uuid string UUID public du colis.
     * @responseField data.*.reference string Référence logistique publique.
     * @responseField data.*.tracking_url string URL de suivi public.
     * @responseField data.*.status string Statut métier du colis.
     * @responseField data.*.direction string Sens du colis pour ce compte : outgoing si le compte est expéditeur, incoming s’il accède comme destinataire vérifié.
     * @responseField data.*.origin string Ville de départ.
     * @responseField data.*.destination string Ville d’arrivée.
     * @responseField data.*.recipient_name string Nom du destinataire, masqué sans OTP vérifié.
     * @responseField data.*.weight_grams integer Poids constaté, en grammes.
     * @responseField data.*.can_pay boolean Vrai si le colis peut encore être réglé par cet utilisateur.
     * @responseField data.*.can_receipt boolean Vrai si le reçu peut être téléchargé.
     * @responseField data.*.line_name string|null Libellé de la ligne de transport du départ affecté. Null avant affectation.
     * @responseField data.*.last_seen_city string|null Dernière ville où un jalon public a été observé, lue sur les jalons chargés pour la liste. Null tant qu’aucun jalon localisé n’existe.
     * @responseField data.*.timeline array Jalons de suivi publics (kind, observed_at, city), identiques à ceux du détail.
     * @responseField meta.current_page integer Page courante (pagination de 25 colis).
     * @responseField meta.per_page integer Taille de page fixe : 25.
     * @responseField meta.total integer Nombre total de colis accessibles.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return ParcelResource::collection($this->access->customer($request->user())->with(ParcelResource::relations())->latest('id')->paginate(25));
    }

    /**
     * Détail d’un colis du titulaire ou d’un destinataire vérifié.
     * Retourne les jalons, le devis, les flags d’action et l’état de remise. Le code de retrait et les hashes ne sont jamais retournés.
     *
     * @authenticated
     *
     * @urlParam uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Détail du colis renvoyé" {"data":{"uuid":"00000000-0000-4000-8000-000000000010","reference":"KC-20261119-95262","status":"weighed","direction":"outgoing","origin":"Cotonou","destination":"Parakou","recipient_name":"Destinataire privé","weight_grams":5000,"can_pay":false,"can_receipt":false,"withdraw_by":null,"line_name":null,"last_seen_city":"Cotonou","eta":null,"timeline":[{"kind":"weighed","observed_at":"2026-11-20T09:15:00+01:00","city":"Cotonou"}],"active_payment":{"uuid":"00000000-0000-4000-8000-000000000021","status":"pending","provider":"fedapay","method":"mobile_money","amount":1500,"currency":"XOF","created_at":"2026-11-20T09:20:00+01:00","expires_at":"2026-11-20T09:35:00+01:00"}}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable pour cet utilisateur" {"message":"Ressource introuvable."}
     *
     * @responseField data.uuid string UUID public du colis.
     * @responseField data.reference string Référence logistique publique.
     * @responseField data.status string Statut métier courant du colis.
     * @responseField data.direction string Sens du colis pour ce compte : outgoing (expéditeur) ou incoming (destinataire vérifié).
     * @responseField data.origin string Ville de départ.
     * @responseField data.destination string Ville d’arrivée.
     * @responseField data.recipient_name string Nom du destinataire (pas de téléphone ni de contenu).
     * @responseField data.weight_grams integer Poids constaté, en grammes.
     * @responseField data.can_pay boolean Vrai si le colis peut être réglé.
     * @responseField data.can_receipt boolean Vrai si le reçu est disponible.
     * @responseField data.withdraw_by string Date limite de retrait. Null si non encore calculée.
     * @responseField data.eta string Arrivée estimée au hub d’arrivée.
     * @responseField data.line_name string|null Libellé de la ligne de transport du départ affecté. Null avant affectation.
     * @responseField data.last_seen_city string|null Dernière ville observée sur un jalon. Null sans jalon localisé.
     * @responseField data.timeline[].kind string Type de jalon public.
     * @responseField data.timeline[].observed_at string Horodatage du jalon.
     * @responseField data.timeline[].city string|null Ville où le jalon a été observé, comme sur le suivi public.
     * @responseField data.active_payment object|null Tentative de paiement encore en attente sur le devis courant : uuid, status, provider, method, amount, currency, created_at, expires_at. Null si aucune ne bloque un nouveau paiement.
     */
    public function show(Request $request, Parcel $parcel): ParcelResource
    {
        $parcel = $this->access->customer($request->user())->with(ParcelResource::detailRelations())->findOrFail($parcel->id);

        return new ParcelResource($parcel);
    }

    /**
     * Annule un colis encore au statut pré-enregistré, avant inspection ou paiement.
     * Un colis refusé, payé, affecté ou remis ne peut jamais être annulé par cette opération.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Colis pré-enregistré annulé" {"data":{"uuid":"00000000-0000-4000-8000-000000000010","reference":null,"status":"cancelled","origin":"Cotonou","destination":"Parakou","can_pay":false,"timeline":[{"kind":"cancelled","observed_at":"2026-11-20T09:20:00+01:00"}]}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable pour cet utilisateur" {"message":"Ressource introuvable."}
     * @response 409 scenario="Annulation impossible dans ce statut" {"message":"Le colis ne peut pas être annulé dans son statut actuel."}
     *
     * @responseField data.uuid string UUID public du colis annulé.
     * @responseField data.status string Statut après annulation : cancelled.
     * @responseField data.reference string Référence logistique. Null pour un colis annulé avant référencement.
     * @responseField data.can_pay boolean Toujours faux après annulation.
     */
    public function cancel(Request $request, Parcel $parcel): ParcelResource
    {
        $this->access->require($request->user(), 'parcels.customer');

        return new ParcelResource($this->intake->cancel($parcel, $request->user(), false)->load(ParcelResource::relations()));
    }

    /**
     * Suivre un colis par sa référence logistique publique.
     *
     * Contrat public minimal : référence, statut, trajet, poids, échéance de retrait, ETA et jalons publics.
     * Ne retourne jamais le nom, le téléphone, le contenu, le code de retrait, les hashes, les UUID internes
     * ou le payload d’un prestataire. Le statut `incident` signale un incident bloquant non résolu, sans détail.
     *
     * @unauthenticated
     *
     * @urlParam reference string required Référence logistique publique. Example: KC-20261119-95262
     *
     * @response 200 scenario="Suivi public du colis renvoyé" {"data":{"reference":"KC-20261119-95262","status":"in_transit","origin":"Cotonou","destination":"Parakou","weight_grams":5000,"withdraw_by":null,"eta":"2026-11-20T18:30:00+01:00","last_event_at":"2026-11-20T14:05:00+01:00","timeline":[{"kind":"registered","observed_at":"2026-11-19T10:15:00+01:00","city":"Cotonou"},{"kind":"assigned","observed_at":"2026-11-20T08:00:00+01:00","city":"Cotonou"},{"kind":"in_transit","observed_at":"2026-11-20T14:05:00+01:00","city":"Parakou"}]}}
     * @response 404 scenario="Référence inconnue — 404 neutre" {"message":"Ressource introuvable."}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data.reference string Référence logistique publique recherchée.
     * @responseField data.status string Statut public : registered, assigned, in_transit, available, delivered, incident…
     * @responseField data.origin string Ville de départ.
     * @responseField data.destination string Ville d’arrivée.
     * @responseField data.weight_grams integer Poids constaté, en grammes.
     * @responseField data.withdraw_by string Date limite de retrait avant retour à l’expéditeur.
     * @responseField data.eta string Arrivée estimée au hub d’arrivée.
     * @responseField data.last_event_at string Horodatage du dernier jalon public.
     * @responseField data.timeline[].kind string Type de jalon public.
     * @responseField data.timeline[].observed_at string Horodatage du jalon.
     * @responseField data.timeline[].city string Ville où le jalon a été enregistré.
     */
    public function tracking(Request $request, string $reference): JsonResponse|Response
    {
        $parcel = Parcel::query()->where('reference', $reference)
            ->with(ParcelPublicTrackingResource::relations())->first();

        return $this->publicTracking($request, $parcel);
    }

    /**
     * Suivre un colis via un lien partagé révocable.
     *
     * Le jeton est aléatoire (48 caractères) et seul son hash SHA-256 est stocké. La révocation invalide immédiatement
     * l’ancien lien (404). Le payload est strictement identique au suivi public par référence, sans PII.
     *
     * @unauthenticated
     *
     * @urlParam token string required Jeton de partage opaque de 48 caractères. Example: AbCdEfGhIjKlMnOpQrStUvWxYz0123456789ABCDEFGHIJKL
     *
     * @response 200 scenario="Suivi public via lien partagé renvoyé" {"data":{"reference":"KC-20261119-95262","status":"available","origin":"Cotonou","destination":"Parakou","weight_grams":5000,"withdraw_by":"2026-12-19T10:00:00+01:00","eta":"2026-11-20T18:30:00+01:00","last_event_at":"2026-11-20T18:10:00+01:00","timeline":[{"kind":"registered","observed_at":"2026-11-19T10:15:00+01:00","city":"Cotonou"},{"kind":"available","observed_at":"2026-11-20T18:10:00+01:00","city":"Parakou"}]}}
     * @response 404 scenario="Lien inconnu ou révoqué — 404 neutre" {"message":"Ressource introuvable."}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     */
    public function shared(Request $request, string $token): JsonResponse|Response
    {
        $parcel = Parcel::query()->where('share_hash', hash('sha256', $token))
            ->with(ParcelPublicTrackingResource::relations())->first();

        return $this->publicTracking($request, $parcel);
    }

    /**
     * Même adresse pour tous : page lisible dans un navigateur (QR, lien reçu
     * par message), JSON inchangé pour les applications.
     */
    private function publicTracking(Request $request, ?Parcel $parcel): JsonResponse|Response
    {
        if ($request->prefers(['application/json', 'text/html']) === 'text/html') {
            return response()->view('parcels.tracking', [
                'tracking' => $parcel === null
                    ? null
                    : json_decode((new ParcelPublicTrackingResource($parcel))->toJson(), true),
            ], $parcel === null ? 404 : 200)
                ->header('Cache-Control', 'no-store')
                ->header('Vary', 'Accept')
                ->header('X-Robots-Tag', 'noindex');
        }

        if ($parcel === null) {
            return $this->publicNotFound();
        }

        return (new ParcelPublicTrackingResource($parcel))->response()
            ->header('Cache-Control', 'no-store')
            ->header('Vary', 'Accept');
    }

    /**
     * Réponse 404 neutre des endpoints publics de suivi.
     *
     * Un suivi public ne doit jamais divulguer de détail interne, même si le
     * rendu des exceptions est en mode verbeux sur un environnement donné.
     */
    private function publicNotFound(): JsonResponse
    {
        return response()->json(['message' => __('parcels.not_found')], 404)->header('Cache-Control', 'no-store');
    }

    /**
     * Crée ou remplace le lien de suivi révocable d’un colis payé et référencé.
     * Réservé à l’expéditeur propriétaire. Chaque appel émet un nouveau jeton et invalide l’ancien.
     * Retourne un chemin relatif ; le jeton complet n’est ni journalisé ni stocké en clair.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Nouveau lien de suivi émis" {"data":{"path":"/api/v1/parcels/shared/AbCdEfGhIjKlMnOpQrStUvWxYz0123456789ABCDEFGHIJKL"}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable, non référencé ou non détenu par l’appelant" {"message":"Ressource introuvable."}
     *
     * @responseField data.path string Chemin relatif du lien de suivi, à préfixer par l’URL de l’API. Le jeton complet n’est jamais renvoyé deux fois.
     */
    public function share(Request $request, Parcel $parcel): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.customer');
        abort_unless($parcel->sender_user_id === $request->user()->id && $parcel->reference !== null, 404, __('parcels.not_found'));
        $token = Str::random(48);
        DB::transaction(function () use ($parcel, $request, $token): void {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            $parcel->update(['share_hash' => hash('sha256', $token)]);
            $parcel->record('tracking_link_issued', $request->user(), channel: 'customer');
        });

        return response()->json(['data' => ['path' => '/api/v1/parcels/shared/'.$token]]);
    }

    /**
     * Révoque immédiatement le lien de suivi partagé.
     * Réservé à l’expéditeur propriétaire. Le jeton précédent renvoie ensuite 404, sans révéler l’existence du colis.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 204 scenario="Lien de suivi révoqué — aucun contenu renvoyé"
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable ou non détenu par l’appelant" {"message":"Ressource introuvable."}
     */
    public function revokeShare(Request $request, Parcel $parcel): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.customer');
        abort_unless($parcel->sender_user_id === $request->user()->id, 404, __('parcels.not_found'));
        DB::transaction(function () use ($parcel, $request): void {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            $parcel->update(['share_hash' => null]);
            $parcel->record('tracking_link_revoked', $request->user(), channel: 'customer');
        });

        return response()->json(null, 204);
    }

    /**
     * Liste les moyens de paiement autorisés pour le trajet du colis.
     * Réservé à l’expéditeur propriétaire. Les prestataires sont filtrés par pays et les capacités Wallet selon les réglages Colis.
     * Aucun secret ni payload prestataire n’est exposé.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Moyens de paiement autorisés pour le trajet" {"data":{"country":"BJ","currency":"XOF","methods":[{"code":"mobile_money","label":"Mobile Money","enabled":false,"providers":[]},{"code":"card","label":"Carte bancaire","enabled":false,"providers":[]},{"code":"wallet","label":"Wallet KORA","enabled":true,"availability":"points_only","providers":[],"requires":["wallet_amount"],"capabilities":{"cash":false,"points":true},"min_points_amount":100,"point_value_fcfa":1}]}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable ou non détenu par l’appelant" {"message":"Ressource introuvable."}
     *
     * @responseField data.country string Pays ISO du trajet, qui filtre les prestataires disponibles.
     * @responseField data.currency string Devise ISO des montants.
     * @responseField data.methods[].providers[].networks array Codes de réseaux Mobile Money réellement encaissables dans le pays du trajet de ce colis.
     * @responseField data.methods[].providers[].network_options array Catalogue des réseaux : code, libellé serveur (distinct par pays) et pays ISO.
     * @responseField data.methods[].code string Code du moyen : mobile_money, card, wallet.
     * @responseField data.methods[].label string Libellé affichable du moyen de paiement.
     * @responseField data.methods[].enabled boolean Faux si aucun prestataire compatible avec le pays ou si le Wallet est désactivé pour le trajet.
     * @responseField data.methods[].availability string Restriction d’usage éventuelle, ex. points_only pour le Wallet.
     * @responseField data.methods[].requires array Champs requis en complément du moyen, ex. wallet_amount.
     * @responseField data.methods[].capabilities.cash boolean Vrai si la part cash du Wallet est autorisée dans les réglages Colis.
     * @responseField data.methods[].capabilities.points boolean Vrai si les points de fidélité sont utilisables.
     * @responseField data.methods[].min_points_amount integer Nombre minimal de points utilisables par paiement.
     * @responseField data.methods[].point_value_fcfa integer Valeur d’un point en devise locale.
     */
    public function methods(Request $request, Parcel $parcel, PaymentManager $manager): JsonResponse
    {
        $this->access->require($request->user(), 'parcels.customer');
        abort_unless($parcel->sender_user_id === $request->user()->id, 404, __('parcels.not_found'));
        $country = strtoupper((string) $parcel->depositHub?->agency?->country);
        $catalog = $manager->catalog($country);
        $methods = array_map(function (array $method) use ($country): array {
            if ($method['code'] === 'wallet') {
                $method['capabilities']['cash'] = $method['capabilities']['cash'] && app(OperationsSettings::class)->parcelWalletCashEnabled;
                $method['enabled'] = $method['capabilities']['cash'] || $method['capabilities']['points'];
                $method['label'] = 'Wallet KORA';
            } else {
                $method['providers'] = array_values(array_filter($method['providers'], fn (array $provider): bool => in_array($country, $provider['countries'], true)));
                $method['enabled'] = $method['providers'] !== [];
            }

            return $method;
        }, $catalog['methods']);

        return response()->json(['data' => ['country' => $country, 'currency' => app(GeneralSettings::class)->currency, 'methods' => $methods]]);
    }

    /**
     * Initie le paiement du dernier devis pesé.
     * Le montant envoyé doit correspondre exactement au devis serveur ; sinon 409. `idempotency_key` évite un double débit.
     * Un colis refusé ou bloqué par un incident ne peut jamais être payé.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 201 scenario="Paiement initié" {"data":{"uuid":"00000000-0000-4000-8000-000000000020","status":"confirmed","amount":1500,"currency":"XOF","method":"wallet","provider":"wallet","provider_reference":null,"provider_transaction_id":null,"confirmed_at":"2026-11-20T09:30:00+01:00","last_verified_at":null,"next_action":"show_parcel","polling_interval_seconds":10}}
     * @response 200 scenario="Rejeu idempotent : paiement existant renvoyé" {"data":{"uuid":"00000000-0000-4000-8000-000000000020","status":"confirmed","amount":1500,"currency":"XOF","method":"wallet","provider":"wallet","provider_reference":null,"provider_transaction_id":null,"confirmed_at":"2026-11-20T09:30:00+01:00","last_verified_at":null,"next_action":"show_parcel","polling_interval_seconds":10}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis ou paiement introuvable" {"message":"Ressource introuvable."}
     * @response 409 scenario="Montant différent du devis serveur" {"message":"Le montant doit correspondre au dernier devis pesé.","error":{"code":"amount_must_match_quote","message":"Le montant doit correspondre au dernier devis pesé."}}
     * @response 409 scenario="Tentative déjà en vol" {"message":"Un paiement est déjà en cours pour ce colis.","error":{"code":"payment_in_progress","message":"Un paiement est déjà en cours pour ce colis."}}
     * @response 409 scenario="Devis plus encaissable" {"message":"Le devis de ce colis ne peut plus être encaissé.","error":{"code":"quote_no_longer_collectible","message":"Le devis de ce colis ne peut plus être encaissé."}}
     * @response 409 scenario="Aucun devis encaissable" {"message":"Ce colis n’a aucun devis encaissable.","error":{"code":"parcel_no_collectible_quote","message":"Ce colis n’a aucun devis encaissable."}}
     * @response 409 scenario="Clé d’idempotence réutilisée" {"message":"Cette clé de paiement a déjà été utilisée.","error":{"code":"payment_key_reused","message":"Cette clé de paiement a déjà été utilisée."}}
     * @response 422 scenario="Moyen de paiement refusé ou données invalides" {"message":"Le moyen de paiement cash n’est pas disponible depuis l’application.","errors":{"method":["Le moyen de paiement cash n’est pas disponible depuis l’application."]}}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data.uuid string UUID public du paiement, à réutiliser pour la consultation et la vérification.
     * @responseField data.status string État du paiement : pending, confirmed, failed.
     * @responseField data.amount integer Montant réellement débité, en devise du trajet.
     * @responseField data.currency string Devise ISO du paiement.
     * @responseField data.method string Moyen effectivement utilisé : mobile_money, card, wallet.
     * @responseField data.provider string Prestataire de paiement retenu par le serveur.
     * @responseField data.provider_reference string Référence opaque du prestataire, sans payload brut.
     * @responseField data.provider_transaction_id string Identifiant de transaction côté prestataire, null avant confirmation.
     * @responseField data.confirmed_at string Horodatage de confirmation définitive. Null tant que pending.
     * @responseField data.last_verified_at string Dernière vérification auprès du prestataire.
     * @responseField data.next_action string Prochaine action attendue du client : verify, show_parcel…
     * @responseField data.failure object Détail d’un échec : code machine stable (payment_declined, payment_cancelled, payment_timeout) et message affichable. Absent tant que la tentative peut encore aboutir.
     * @responseField data.polling_interval_seconds integer Intervalle conseillé entre deux appels de vérification.
     */
    public function pay(ParcelPaymentRequest $request, Parcel $parcel, ParcelPayments $payments): PaymentResource
    {
        return new PaymentResource($payments->pay($parcel, $request->user(), $request->validated(), false));
    }

    /**
     * Consulte l’état d’une tentative de paiement du colis.
     * Réservé à l’expéditeur propriétaire. Retourne l’état de vérification, le montant et la prochaine action client.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     * @urlParam payment_uuid string required UUID public du paiement. Example: 00000000-0000-4000-8000-000000000020
     *
     * @response 200 scenario="État courant du paiement renvoyé" {"data":{"uuid":"00000000-0000-4000-8000-000000000020","status":"pending","amount":1500,"currency":"XOF","method":"mobile_money","provider":"fedapay","provider_reference":"TEST-REF-001","confirmed_at":null,"last_verified_at":null,"next_action":"verify","polling_interval_seconds":10}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis ou paiement introuvable" {"message":"Ressource introuvable."}
     */
    public function payment(Request $request, Parcel $parcel, Payment $payment): PaymentResource
    {
        $this->assertPaymentOwner($request, $parcel, $payment);

        return new PaymentResource($payment);
    }

    /**
     * Vérifie la transaction auprès du prestataire et met à jour l’état du paiement.
     * Réservé à l’expéditeur propriétaire. Idempotent si le prestataire n’est pas supporté (retourne l’état courant),
     * sinon la vérification est bornée par le rate limit. Aucun payload prestataire n’est retourné.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     * @urlParam payment_uuid string required UUID public du paiement. Example: 00000000-0000-4000-8000-000000000020
     *
     * @response 200 scenario="Vérification prestataire appliquée" {"data":{"uuid":"00000000-0000-4000-8000-000000000020","status":"confirmed","amount":1500,"currency":"XOF","method":"mobile_money","provider":"fedapay","provider_reference":"TEST-REF-001","provider_transaction_id":"TEST-TX-001","confirmed_at":"2026-11-20T09:35:00+01:00","last_verified_at":"2026-11-20T09:35:00+01:00","next_action":"show_parcel","polling_interval_seconds":10}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis ou paiement introuvable" {"message":"Ressource introuvable."}
     * @response 422 scenario="transaction_id invalide" {"message":"The transaction id field must not be greater than 128 characters.","errors":{"transaction_id":["The transaction id field must not be greater than 128 characters."]}}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     *
     * @responseField data.status string État après vérification : pending ou confirmed.
     * @responseField data.confirmed_at string Horodatage de confirmation si le prestataire a validé la transaction.
     * @responseField data.last_verified_at string Horodatage de cette vérification.
     * @responseField data.next_action string Prochaine action attendue du client.
     * @responseField data.failure object Motif d’échec exposé au client dès que le prestataire a tranché : code machine stable et message affichable.
     * @responseField data.polling_interval_seconds integer Intervalle conseillé avant un nouvel appel si le paiement reste pending.
     */
    public function verify(ParcelPaymentRequest $request, Parcel $parcel, Payment $payment, ParcelPayments $payments, PaymentManager $manager): PaymentResource
    {
        $this->assertPaymentOwner($request, $parcel, $payment);

        return new PaymentResource($manager->supports($payment->provider)
            ? $payments->verify($payment, $request->validated('transaction_id'))
            : $payment);
    }

    /**
     * Récupère l’étiquette QR ou le reçu du colis.
     * `label` est accessible au titulaire et au destinataire autorisé, sans nom ni téléphone.
     * `receipt` et `return_receipt` sont réservés à l’expéditeur propriétaire. `handoff_proof` reste une opération OPS
     * et n’est jamais servi par cette API client (404).
     *
     * Forme de la réponse pour `kind=receipt` ou `kind=return_receipt` :
     *
     * ```json
     * {"data":{"kind":"receipt","receipt_status":"provisional","reference":"KC-20261119-95262","currency":"XOF","charge":{"net":1271,"tax":229,"total":1500},"fiscal":{"status":"pending","certified":false},"width_mm":58,"fiscal_status":"pending"}}
     * ```
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Étiquette QR ou reçu renvoyé selon kind" {"data":{"kind":"label","width_mm":58,"reference":"KC-20261119-95262","qr_payload":"https://staging.koraexpress.app/api/v1/parcels/tracking/KC-20261119-95262","esc_pos_base64":"G1A="}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable, document non autorisé ou handoff_proof hors API client" {"message":"Ressource introuvable."}
     * @response 409 scenario="Document indisponible dans cet état" {"message":"Opération incompatible avec l’état du colis ou du trajet."}
     *
     * @responseField data.kind string Document renvoyé : label, receipt ou return_receipt.
     * @responseField data.width_mm integer Largeur d’impression attendue, en millimètres.
     * @responseField data.reference string Référence logistique imprimée sur le document.
     * @responseField data.qr_payload string Contenu du QR de suivi (document label).
     * @responseField data.esc_pos_base64 string Flux d’impression ESC/POS encodé en base64 (document label).
     * @responseField data.receipt_status string Caractère du reçu : provisional ou final.
     * @responseField data.currency string Devise des montants du reçu.
     * @responseField data.charge.net integer Montant hors taxe facturé.
     * @responseField data.charge.tax integer Taxe appliquée.
     * @responseField data.charge.total integer Total TTC facturé.
     * @responseField data.fiscal.status string État de fiscalisation du reçu.
     * @responseField data.fiscal_status string État de fiscalisation, repris à plat pour l’affichage mobile.
     */
    public function documents(ParcelDocumentRequest $request, Parcel $parcel, ParcelDocuments $documents): JsonResponse
    {
        $parcel = $this->access->customer($request->user())->findOrFail($parcel->id);
        $kind = $request->validated('kind') ?? 'label';
        abort_unless(in_array($kind, ['label', 'receipt', 'return_receipt'], true), 404, __('parcels.document_kind_unsupported'));
        if ($kind !== 'label') {
            abort_unless($parcel->sender_user_id === $request->user()->id, 404, __('parcels.not_found'));
        }

        return response()->json(['data' => $documents->render($parcel, $kind)]);
    }

    /**
     * Signale un incident non bloquant sur un colis référencé.
     * Accessible au titulaire ou au destinataire vérifié. Retourne uniquement l’UUID de l’incident, jamais le code
     * de retrait ni le contenu du colis. L’incident est audité et notifié aux OPS.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @bodyParam kind string required Nature du signalement. Example: damage
     * @bodyParam description string required Description factuelle, sans code de retrait. Example: Emballage endommagé
     * @bodyParam idempotency_key string UUID optionnel pour rejouer la déclaration sans créer un second incident. Example: 00000000-0000-4000-8000-000000000099
     *
     * @response 200 scenario="Signalement déjà enregistré pour cette clé d’idempotence" {"data":{"uuid":"00000000-0000-4000-8000-000000000030","blocking":false}}
     * @response 201 scenario="Incident non bloquant enregistré" {"data":{"uuid":"00000000-0000-4000-8000-000000000030","blocking":false}}
     * @response 403 scenario="Permission Colis client manquante" {"message":"Droits insuffisants pour ce périmètre Colis."}
     * @response 404 scenario="Colis introuvable pour cet utilisateur" {"message":"Ressource introuvable."}
     * @response 409 scenario="Colis non référencé ou clé d’idempotence déjà utilisée pour un autre signalement" {"message":"Ce colis n’a pas de référence logistique."}
     * @response 422 scenario="Nature ou description du signalement invalide" {"message":"La valeur sélectionnée pour kind est invalide.","errors":{"kind":["La valeur sélectionnée pour kind est invalide."]}}
     * @response 429 scenario="Quota de requêtes atteint" {"message":"Trop de tentatives. Réessayez dans un instant."}
     */
    public function incident(ParcelOperationRequest $request, Parcel $parcel, ParcelNotifications $notifications): JsonResponse
    {
        $parcel = $this->access->customer($request->user())->findOrFail($parcel->id);
        $data = $request->validated();
        unset($data['blocking']);
        $idempotencyKey = $data['idempotency_key'] ?? null;
        unset($data['idempotency_key']);

        return DB::transaction(function () use ($request, $parcel, $notifications, $data, $idempotencyKey): JsonResponse {
            $parcel = Parcel::query()->lockForUpdate()->findOrFail($parcel->id);
            abort_if($parcel->reference === null, 409, __('parcels.parcel_no_reference'));

            if ($idempotencyKey !== null) {
                $existing = $parcel->incidents()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    abort_unless(
                        $existing->blocking === false
                        && $existing->kind === $data['kind']
                        && $existing->description === $data['description'],
                        409,
                        __('parcels.incident_idempotency_conflict'),
                    );

                    return response()->json(['data' => ['uuid' => $existing->uuid, 'blocking' => false]], 200);
                }
            }

            $incident = $parcel->incidents()->create($data + [
                'blocking' => false,
                'opened_by_id' => $request->user()->id,
                'idempotency_key' => $idempotencyKey,
            ]);
            $parcel->record('incident_reported', $request->user(), details: [
                'incident_uuid' => $incident->uuid,
                'kind' => $incident->kind,
                'blocking' => false,
            ], channel: 'customer');
            $notifications->incident($parcel, $incident->uuid);

            return response()->json(['data' => ['uuid' => $incident->uuid, 'blocking' => false]], 201);
        });
    }

    /**
     * Télécharge le reçu du colis en PDF, pour l’expéditeur propriétaire.
     * Même contrat que le PDF de billet : flux `application/pdf` avec nom de fichier.
     * Le reçu certifié porte le code MECeF et son QR ; le reçu provisoire l’indique explicitement.
     * Un reçu indisponible (colis non réglé, sans référence, annulé) renvoie 422 `parcel_receipt_unavailable`,
     * distinct d’une panne de génération.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Reçu PDF renvoyé" <<binary>>
     * @response 403 scenario="Compte non expéditeur du colis" {"message":"Le reçu n’est disponible que pour l’expéditeur du colis."}
     * @response 404 scenario="Colis introuvable pour cet utilisateur" {"message":"Ressource introuvable."}
     * @response 422 scenario="Reçu indisponible (non réglé, annulé, sans référence)" {"error":{"code":"parcel_receipt_unavailable","message":"Le reçu de ce colis n’est pas disponible : il n’a pas été réglé ou n’a pas de référence."}}
     * @response 500 scenario="Échec de génération du PDF" {"error":{"code":"parcel_receipt_generation_failed","message":"Le reçu n’a pas pu être généré."}}
     */
    public function receiptPdf(Request $request, Parcel $parcel, ParcelReceipts $receipts, GenerateParcelReceiptPdfAction $pdf): Response|JsonResponse
    {
        $parcel = $this->access->customer($request->user())->findOrFail($parcel->id);
        abort_unless($parcel->sender_user_id === $request->user()->id, 403, __('parcels.receipt_forbidden'));

        $settled = $parcel->reference !== null
            && $parcel->charges()->where('return_leg', false)->whereNull('superseded_at')->whereNotNull('settled_payment_id')->exists();

        if (! $settled) {
            return response()->json([
                'error' => [
                    'code' => 'parcel_receipt_unavailable',
                    'message' => __('parcels.receipt_unavailable'),
                ],
            ], 422);
        }

        try {
            $generated = $pdf->render($receipts->build($parcel, 'receipt'), (string) $parcel->reference);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'error' => [
                    'code' => 'parcel_receipt_generation_failed',
                    'message' => __('parcels.receipt_generation_failed'),
                ],
            ], 500);
        }

        return response($generated['content'], Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$generated['filename'].'"',
            'Content-Length' => (string) strlen($generated['content']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Télécharge le bordereau d’envoi du colis en PDF, pour l’expéditeur propriétaire.
     * Réutilise la mise en page A4 paysage de l’impression au guichet. Un statut qui n’autorise pas
     * l’impression renvoie 422 `parcel_label_unavailable`.
     *
     * @authenticated
     *
     * @urlParam parcel_uuid string required UUID public du colis. Example: 00000000-0000-4000-8000-000000000010
     *
     * @response 200 scenario="Bordereau PDF renvoyé" <<binary>>
     * @response 403 scenario="Compte non expéditeur du colis" {"message":"Le bordereau n’est disponible que pour l’expéditeur du colis."}
     * @response 404 scenario="Colis introuvable pour cet utilisateur" {"message":"Ressource introuvable."}
     * @response 422 scenario="Bordereau indisponible dans cet état" {"error":{"code":"parcel_label_unavailable","message":"Le bordereau de ce colis n’est pas disponible dans son état actuel."}}
     * @response 500 scenario="Échec de génération du PDF" {"error":{"code":"parcel_label_generation_failed","message":"Le bordereau n’a pas pu être généré."}}
     */
    public function labelPdf(Request $request, Parcel $parcel, ParcelLabelDocument $document, GenerateParcelLabelPdfAction $pdf): Response|JsonResponse
    {
        $parcel = $this->access->customer($request->user())->findOrFail($parcel->id);
        abort_unless($parcel->sender_user_id === $request->user()->id, 403, __('parcels.label_forbidden'));

        if ($parcel->reference === null || $parcel->reference === '' || ! ParcelLabelDocument::statusAllowsPrinting($parcel->status)) {
            return response()->json([
                'error' => [
                    'code' => 'parcel_label_unavailable',
                    'message' => __('parcels.label_unavailable'),
                ],
            ], 422);
        }

        try {
            $generated = $pdf->render($document->build($parcel), (string) $parcel->reference);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'error' => [
                    'code' => 'parcel_label_generation_failed',
                    'message' => __('parcels.label_generation_failed'),
                ],
            ], 500);
        }

        return response($generated['content'], Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$generated['filename'].'"',
            'Content-Length' => (string) strlen($generated['content']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertPaymentOwner(Request $request, Parcel $parcel, Payment $payment): void
    {
        $this->access->require($request->user(), 'parcels.customer');
        abort_unless($parcel->sender_user_id === $request->user()->id
            && $parcel->charges()->whereKey($payment->parcel_charge_id)->exists(), 404);
    }
}
