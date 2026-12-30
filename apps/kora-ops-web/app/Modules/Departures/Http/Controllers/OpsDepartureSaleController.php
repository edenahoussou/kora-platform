<?php

namespace App\Modules\Departures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Booking\Actions\CalculateItineraryQuoteAction;
use App\Modules\Booking\Actions\CreateItineraryHoldAction;
use App\Modules\Booking\Actions\ItineraryLegQuoteRequest;
use App\Modules\Booking\Actions\ResolvePayerContextAction;
use App\Modules\Booking\Actions\UpdateReservationPassengersAction;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Data\ReservationStatus;
use App\Modules\Booking\Http\Resources\ReservationResource;
use App\Modules\Booking\Models\ItineraryQuote;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Data\SeatStatus;
use App\Modules\BusNetwork\Models\Seat;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Actions\RecordOnboardSalePaymentAction;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Exceptions\OnboardSaleException;
use App\Modules\Departures\Http\Requests\OnboardSaleHoldRequest;
use App\Modules\Departures\Http\Requests\OnboardSalePassengersRequest;
use App\Modules\Departures\Http\Requests\OnboardSalePaymentRequest;
use App\Modules\Departures\Http\Requests\OnboardSaleQuoteRequest;
use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Services\OnboardSaleGuard;
use App\Modules\DynamicPricing\Actions\CalculateQuoteAction;
use App\Modules\Payments\Actions\RecordCounterSalePaymentAction;
use App\Modules\SeatInventory\Actions\BuildSeatAvailabilityAction;
use App\Modules\Ticketing\Data\TicketIssuanceStatus;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Jobs\IssueReservationTicketsJob;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\enum_value;

/**
 * @group OPS Mobile — Vente convoyeur
 *
 * Vente de billets par le convoyeur sur SON départ en cours (MEZ-196 /
 * MEZ-197). Le départ sert de périmètre : pas de recherche d'itinéraire,
 * le convoyeur est déjà dessus. La chaîne réutilise le moteur de vente
 * existant (devis → hold → passagers) avec le canal `onboard` ; la
 * fenêtre de vente en ligne ne s'applique pas, les gardes propres au
 * canal sont dans OnboardSaleGuard.
 *
 * L'encaissement (payment + émission du billet) n'est pas exposé dans ce
 * lot : il attend les arbitrages d'exploitation (modes acceptés, circuit
 * de caisse, fiscalisation).
 *
 * Authentification : auth:sanctum (login existant) + terminal enregistré
 * et actif. Erreurs fonctionnelles : `{ "error": { "code", "message" } }`,
 * le mobile s'appuie sur le code.
 */
class OpsDepartureSaleController extends Controller
{
    public function __construct(
        private OnboardSaleGuard $guard,
        private DepartureStopTimeResolver $stopTimeResolver,
        private BuildSeatAvailabilityAction $seatAvailability,
    ) {}

    /**
     * Contexte de vente du départ courant.
     *
     * Départ affecté au convoyeur : ligne, statut, arrêts du trajet dans
     * le sens de circulation (avec heures prévues) et résumé des places.
     * Le mobile ne cherche jamais un départ : il lit celui auquel le
     * convoyeur est affecté via GET /ops/departures, puis appelle ici.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 200 scenario="Contexte de vente" {
     *   "data": {
     *     "departure": {
     *       "uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e",
     *       "status": "departed",
     *       "departure_date": "2026-10-01",
     *       "departure_time": "08:00",
     *       "line": { "uuid": "5f2e4b2a-8f1a-4b3e-9a1a-2f4b6c8d0e21", "code": "COT-PNV", "name": "Cotonou - Porto-Novo" }
     *     },
     *     "stops": [
     *       { "uuid": "a1…", "name": "Cotonou Gare", "city": "Cotonou", "circulation_index": 0, "departure_at": "2026-10-01T07:00:00Z", "arrival_at": null },
     *       { "uuid": "b2…", "name": "Porto-Novo Gare", "city": "Porto-Novo", "circulation_index": 1, "departure_at": null, "arrival_at": "2026-10-01T08:00:00Z" }
     *     ],
     *     "seat_summary": { "sellable": 58, "occupied_or_held": 41, "available": 17 }
     *   }
     * }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 422 scenario="Départ non vendable" { "error": { "code": "departure_not_sellable", "message": "La vente convoyeur n'est possible que sur un départ en embarquement ou en route." } }
     */
    public function context(Request $request, Departure $departure): JsonResponse
    {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);

        $departure->loadMissing(['line:id,uuid,code,name', 'bus.seats']);

        return response()->json(['data' => [
            'channel' => $this->guard->channel($user)->value, 'departure' => [
                'uuid' => $departure->uuid,
                'status' => $departure->status->value,
                'departure_date' => $departure->departure_date->toDateString(),
                'departure_time' => $departure->departure_time,
                'line' => [
                    'uuid' => $departure->line->uuid,
                    'code' => $departure->line->code,
                    'name' => $departure->line->name,
                ],
            ],
            'stops' => $this->serializeStops($departure),
            'seat_summary' => $this->seatSummary($departure),
        ]]);
    }

    /**
     * Segments encore vendables avec tarif et places disponibles.
     *
     * Chaque couple (montée, descente) du trajet, dans le sens de
     * circulation, qui dispose d'un tarif actif. Le montant est le tarif
     * de base : le prix exact (règles dynamiques éventuelles) est confirmé
     * par POST sale/quote.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 200 scenario="Segments vendables" {
     *   "data": [
     *     {
     *       "origin_stop": { "uuid": "a1…", "name": "Cotonou Gare", "city": "Cotonou" },
     *       "destination_stop": { "uuid": "b2…", "name": "Porto-Novo Gare", "city": "Porto-Novo" },
     *       "base_amount": 1500,
     *       "currency": "XOF",
     *       "available_seats": 17
     *     }
     *   ]
     * }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 422 scenario="Départ non vendable" { "error": { "code": "departure_not_sellable", "message": "La vente convoyeur n'est possible que sur un départ en embarquement ou en route." } }
     */
    public function segments(
        Request $request,
        Departure $departure,
        CalculateQuoteAction $calculateQuote,
    ): JsonResponse {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);

        $stops = $this->guard->tripStops($departure);
        $departure->loadMissing(['bus.seats']);
        $occupying = $this->seatAvailability->loadOccupyingSegmentsForDepartures([$departure->id]);

        $segments = [];
        foreach ($stops as $i => $origin) {
            foreach ($stops as $j => $destination) {
                if ($j <= $i) {
                    continue;
                }

                $fare = $calculateQuote->resolveActiveFare($departure, $origin, $destination);
                if ($fare === null) {
                    continue;
                }

                $segments[] = [
                    'origin_stop' => $this->serializeStop($origin),
                    'destination_stop' => $this->serializeStop($destination),
                    'base_amount' => (int) $fare->base_amount,
                    'currency' => $fare->currency,
                    'available_seats' => $this->seatAvailability->countAvailableFromLoadedSegments($departure, $origin, $destination, $occupying),
                ];
            }
        }

        return response()->json(['data' => $segments]);
    }

    /**
     * Devis d'un segment pour la vente convoyeur.
     *
     * Émet un devis immuable (itinerary_quote_uuid) sur le départ du
     * convoyeur, canal `onboard`. Le devis expire comme tout devis
     * (voir expires_at) ; le hold doit le consommer avant.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 201 scenario="Devis émis" {
     *   "data": {
     *     "itinerary_quote_uuid": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb70",
     *     "channel": "onboard",
     *     "passenger_count": 2,
     *     "total_amount": 3000,
     *     "currency": "XOF",
     *     "expires_at": "2026-10-01T08:15:00Z",
     *     "leg": {
     *       "origin_stop_uuid": "a1…", "destination_stop_uuid": "b2…",
     *       "base_amount": 1500, "final_amount": 1500
     *     }
     *   }
     * }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 422 scenario="Segment invalide" { "error": { "code": "invalid_segment", "message": "Les arrêts demandés ne font pas partie du trajet de ce départ." } }
     */
    public function quote(
        OnboardSaleQuoteRequest $request,
        Departure $departure,
        CalculateItineraryQuoteAction $calculateQuote,
    ): JsonResponse {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);

        $originStop = Stop::query()->where('uuid', $request->string('origin_stop_uuid')->toString())->firstOrFail();
        $destinationStop = Stop::query()->where('uuid', $request->string('destination_stop_uuid')->toString())->firstOrFail();
        $this->guard->assertSegment($departure, $originStop, $destinationStop);

        $passengerCount = (int) $request->integer('passenger_count', 1);

        $result = $calculateQuote->handle(
            [new ItineraryLegQuoteRequest(
                departure: $departure,
                originStop: $originStop,
                destinationStop: $destinationStop,
            )],
            $passengerCount,
            $user,
            null,
            $this->guard->channel($user),
        );

        $legQuote = $result->legQuotes[0];

        return response()->json(['data' => [
            'itinerary_quote_uuid' => $result->itineraryQuote->uuid,
            'channel' => $this->guard->channel($user)->value,
            'passenger_count' => $passengerCount,
            'total_amount' => $result->totalAmount,
            'currency' => $result->currency,
            'expires_at' => $result->itineraryQuote->expires_at->toIso8601String(),
            'leg' => [
                'origin_stop_uuid' => $originStop->uuid,
                'destination_stop_uuid' => $destinationStop->uuid,
                'base_amount' => (int) $legQuote->base_amount,
                'final_amount' => (int) $legQuote->final_amount,
            ],
        ]], 201);
    }

    /**
     * Blocage de siège (hold) pour la vente convoyeur.
     *
     * Réservation créée au canal `onboard`, siège verrouillé
     * atomiquement. Idempotent : rejouer la même idempotency_key rend la
     * même réservation, sans second hold. Le devis doit viser le départ
     * de l'URL.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 201 scenario="Hold créé" { "data": { "uuid": "reservation-uuid", "status": "held", "channel": "onboard" } }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 422 scenario="Siège indisponible" { "message": "Le siège demandé n'est plus disponible.", "errors": { "passengers": ["Le siège demandé n'est plus disponible."] } }
     */
    public function hold(
        OnboardSaleHoldRequest $request,
        Departure $departure,
        CreateItineraryHoldAction $createHold,
        ResolvePayerContextAction $resolvePayer,
    ): JsonResponse {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);

        $quote = ItineraryQuote::query()
            ->with('legs')
            ->where('uuid', $request->string('itinerary_quote_uuid')->toString())
            ->firstOrFail();

        // Le devis consommé doit viser le départ de l'URL : sinon un
        // convoyeur bloquerait un siège sur le départ d'un collègue.
        $quoteLeg = $quote->legs->first();
        if ($quote->legs->count() !== 1 || $quoteLeg === null || $quoteLeg->departure_id !== $departure->id) {
            throw OnboardSaleException::invalidSegment('Le devis ne correspond pas à ce départ.');
        }

        if ($this->guard->channel($user) === ReservationChannel::Counter) {
            app(RecordCounterSalePaymentAction::class)->openCashSession($user);
        }
        $reservation = $createHold->handle(
            user: $user,
            itineraryQuote: $quote,
            seatAssignments: $request->seatAssignments(),
            channel: $this->guard->channel($user),
            idempotencyKey: $request->string('idempotency_key')->toString(),
            payer: $resolvePayer->handle($user, $request->payer()),
        );

        return (new ReservationResource($reservation))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Données voyageurs d'une réservation de vente convoyeur.
     *
     * Renseigne les identités avant encaissement : le billet est émis au
     * nom du voyageur, pas du convoyeur. La réservation doit être un hold
     * `onboard` de ce départ, créé par le convoyeur appelant.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     * @urlParam reservation string required UUID public de la réservation. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb71
     *
     * @response 200 scenario="Voyageurs enregistrés" { "data": { "uuid": "reservation-uuid", "status": "held" } }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 404 scenario="Réservation hors départ" { "error": { "code": "reservation_not_on_this_departure", "message": "Cette réservation n'appartient pas à une vente convoyeur de ce départ." } }
     */
    public function passengers(
        OnboardSalePassengersRequest $request,
        Departure $departure,
        Reservation $reservation,
        UpdateReservationPassengersAction $updatePassengers,
    ): JsonResponse {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);
        $this->guard->assertReservationOnDeparture($departure, $reservation, $user);

        try {
            $updated = $updatePassengers->handle($reservation, $user, $request->passengersData());
        } catch (AuthorizationException $exception) {
            // Le garde-fou métier de l'action exige created_by = appelant ;
            // pour le mobile, toute réservation hors de sa main est un 404.
            Log::notice('Onboard sale passengers refused by ownership check', [
                'departure_uuid' => $departure->uuid,
                'reservation_uuid' => $reservation->uuid,
            ]);

            throw OnboardSaleException::reservationNotOnThisDeparture();
        }

        return (new ReservationResource($updated))->response();
    }

    /**
     * Encaissement déclaré d'une vente convoyeur (MEZ-197).
     *
     * Espèces (`method: cash`, avec `cash_received_amount` pour la monnaie)
     * ou Mobile Money DÉCLARÉ (`method: mobile_money` + `mobile_money_network`
     * + `provider_reference`, sans checkout PSP : le convoyeur atteste que
     * le dépôt a été fait, le rapprochement est un acte distinct côté
     * direction). Le montant est recalculé serveur et doit correspondre à
     * `amount`. Idempotent par `idempotency_key` : rejouer la même requête
     * rend le même paiement, jamais un second encaissement.
     *
     * Chaque encaissement crée une créance de suivi (`cash_due` ou
     * `momo_declared`) : le billet est émis immédiatement, indépendamment
     * du reversement ultérieur des espèces par le convoyeur.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @bodyParam reservation_uuid string required UUID public de la réservation (hold `onboard` de ce départ). Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb71
     * @bodyParam method string required `cash` ou `mobile_money`. Example: cash
     * @bodyParam amount integer required Montant total attendu, recalculé et vérifié côté serveur. Example: 5000
     * @bodyParam idempotency_key string required Clé d'idempotence unique par encaissement. Example: 6f1c2a44-8f3d-4f0e-9c21-2f2a9a1c7d55
     * @bodyParam cash_received_amount integer Montant remis en espèces (requis si `cash`, >= amount). Example: 5500
     * @bodyParam mobile_money_network string Réseau MoMo (requis si `mobile_money`). Example: mtn_momo
     * @bodyParam provider_reference string Référence du dépôt MoMo (requise si `mobile_money`). Example: MM-884512
     * @bodyParam payer_phone string Téléphone du payeur (requis si `mobile_money`). Example: +22997000000
     * @bodyParam payer_name string Nom du payeur. Example: Awa Diallo
     *
     * @response 201 scenario="Encaissement enregistré" { "data": { "payment": { "uuid": "…", "status": "confirmed", "method": "cash", "amount": 5000, "change_amount": 500 }, "tickets": [ { "uuid": "…", "short_code": "KABCDEF1", "qr_code": "example", "status": "issued", "issued_at": "2026-12-30T09:00:00+01:00", "reservation_uuid": "…", "passenger": { "uuid": "…", "first_name": "Awa", "last_name": "Bio" }, "segments": [ { "leg_order": 1, "seat_code": "4B", "status": "active" } ] } ], "receivable": { "uuid": "…", "kind": "cash_due", "status": "pending" } } }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     * @response 503 scenario="Billets incomplets" { "message": "Émission des billets incomplète. Réessayez avec la même clé de paiement." }
     * @response 422 scenario="Montant incorrect" { "message": "Le montant du paiement doit correspondre au total calculé par le serveur.", "errors": { "amount": ["Le montant du paiement doit correspondre au total calculé par le serveur."] } }
     */
    public function payment(
        OnboardSalePaymentRequest $request,
        Departure $departure,
        RecordOnboardSalePaymentAction $recordPayment,
    ): JsonResponse {
        $user = $this->guard->assertSeller($request->user(), $departure);
        $this->guard->assertSellable($departure, $user);

        $reservation = Reservation::query()
            ->where('uuid', $request->string('reservation_uuid')->toString())
            ->firstOrFail();
        $this->guard->assertReservationOnDeparture($departure, $reservation, $user);

        try {
            $result = $reservation->channel === ReservationChannel::Counter ? app(RecordCounterSalePaymentAction::class)->execute($reservation, $user, $request->payload()) : $recordPayment->execute($departure, $reservation, $user, $request->payload());
        } catch (ValidationException $exception) {
            Log::warning('Onboard sale payment validation failed', [
                'departure_uuid' => $departure->uuid,
                'reservation_uuid' => $reservation->uuid,
                'errors' => $exception->errors(),
            ]);

            throw $exception;
        }

        $paid = $result['reservation'];
        if ($paid->status === ReservationStatus::Paid) {
            try {
                IssueReservationTicketsJob::dispatchSync($paid->getKey());
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $paid->refresh();
        $passengers = $paid->passengers()->where('status', 'active')->pluck('id');
        $tickets = $paid->tickets()->whereIn('reservation_passenger_id', $passengers)
            ->with(['reservation', 'reservationPassenger.segments.departure', 'reservationPassenger.segments.seat', 'reservationPassenger.segments.originStop', 'reservationPassenger.segments.destinationStop'])
            ->orderBy('id')->get();
        if ($paid->ticket_issuance_status !== TicketIssuanceStatus::Issued
            || $passengers->isEmpty() || $tickets->count() !== $passengers->count()
            || $passengers->diff($tickets->pluck('reservation_passenger_id'))->isNotEmpty()) {
            return response()->json(['message' => 'Émission des billets incomplète. Réessayez avec la même clé de paiement.'], 503);
        }

        return response()->json([
            'data' => [
                'payment' => [
                    'uuid' => $result['payment']->uuid,
                    'status' => $result['payment']->status->value,
                    'method' => $result['payment']->method->value,
                    'amount' => (int) $result['payment']->amount,
                    'currency' => $result['payment']->currency,
                    'cash_received_amount' => $result['payment']->cash_received_amount !== null ? (int) $result['payment']->cash_received_amount : null,
                    'change_amount' => $result['payment']->change_amount !== null ? (int) $result['payment']->change_amount : null,
                    'mobile_money_network' => $result['payment']->mobile_money_network?->value,
                    'provider_reference' => $result['payment']->provider_reference,
                ],
                'tickets' => TicketResource::collection($tickets)->resolve($request),
                'receivable' => ! isset($result['receivable']) ? null : [
                    'uuid' => $result['receivable']->uuid,
                    'kind' => $result['receivable']->kind->value,
                    'status' => $result['receivable']->status->value,
                    'verification_status' => $result['receivable']->verification_status?->value,
                ],
            ],
        ], 201);
    }

    /**
     * Récapitulatif des ventes à bord du convoyeur sur ce départ (MEZ-197) :
     * nombre de billets, totaux espèces et MoMo déclaré, espèces déjà
     * reversées et solde restant à récupérer.
     *
     * @authenticated
     *
     * @header X-Terminal-Serial Numéro de série du terminal. Example: P501-000123
     *
     * @urlParam departure string required UUID public du départ. Example: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e
     *
     * @response 200 scenario="Récapitulatif" { "data": { "tickets_count": 18, "cash_total": 50000, "momo_declared_total": 40000, "cash_remitted": 30000, "cash_outstanding": 20000, "momo_pending_verification": 15000, "currency": "XOF" } }
     * @response 403 scenario="Convoyeur non affecté" { "error": { "code": "not_assigned", "message": "Ce départ ne vous est pas affecté." } }
     */
    public function sales(Request $request, Departure $departure): JsonResponse
    {
        $user = $this->guard->assertSeller($request->user(), $departure);

        $receivables = OnboardReceivable::query()
            ->where('departure_id', $departure->getKey())
            ->where('conductor_user_id', $user->getKey())
            ->get();

        $cashReceivables = $receivables->where('kind', OnboardReceivableKind::CashDue);
        $momoReceivables = $receivables->where('kind', OnboardReceivableKind::MomoDeclared);

        $ticketsCount = Ticket::query()
            ->whereHas('reservation', fn ($query) => $query
                ->where('channel', $this->guard->channel($user)->value)
                ->where('created_by_user_id', $user->getKey())
                ->whereHas('segments', fn ($segments) => $segments->where('departure_id', $departure->getKey())))
            ->count();

        return response()->json([
            'data' => [
                'tickets_count' => $ticketsCount,
                'cash_total' => (int) $cashReceivables->sum('amount'),
                'momo_declared_total' => (int) $momoReceivables->sum('amount'),
                'cash_remitted' => (int) $cashReceivables->sum(fn (OnboardReceivable $receivable): int => $receivable->remittedAmount()),
                'cash_outstanding' => (int) $cashReceivables->sum(fn (OnboardReceivable $receivable): int => $receivable->outstandingAmount()),
                'momo_pending_verification' => (int) $momoReceivables
                    ->where('verification_status', OnboardMomoVerificationStatus::Pending)
                    ->sum('amount'),
                'momo_verified' => (int) $momoReceivables
                    ->where('verification_status', OnboardMomoVerificationStatus::Verified)
                    ->sum('amount'),
                'currency' => $receivables->first()->currency ?? 'XOF',
            ],
        ]);
    }

    /**
     * Arrêts du trajet dans le sens de circulation, avec heures prévues.
     *
     * @return array<int, array<string, mixed>>
     */
    private function serializeStops(Departure $departure): array
    {
        $stops = $this->guard->tripStops($departure);

        return $stops->map(fn (Stop $stop): array => [
            ...$this->serializeStop($stop),
            'circulation_index' => $this->stopTimeResolver->circulationIndexOf($departure, $stop),
            'departure_at' => $this->stopTimeResolver->departureAt($departure, $stop)?->toIso8601String(),
            'arrival_at' => $this->stopTimeResolver->arrivalAt($departure, $stop)?->toIso8601String(),
        ])->values()->all();
    }

    /** @return array{uuid: string, name: string, city: ?string} */
    private function serializeStop(Stop $stop): array
    {
        return [
            'uuid' => $stop->uuid,
            'name' => $stop->name,
            'city' => $stop->city,
        ];
    }

    /**
     * Résumé des places sur l'ensemble du trajet : sièges vendables du
     * bus, ceux déjà occupés ou bloqués par un hold, et le solde.
     *
     * @return array{sellable: int, occupied_or_held: int, available: int}
     */
    private function seatSummary(Departure $departure): array
    {
        $stops = $this->guard->tripStops($departure);

        $sellable = $departure->bus->seats
            ->filter(fn (Seat $seat): bool => (bool) $seat->sellable
                && enum_value($seat->status) === SeatStatus::Active->value)
            ->count();

        $available = $stops->count() >= 2
            ? $this->seatAvailability->countAvailableFromLoadedSegments(
                $departure,
                $stops->first(),
                $stops->last(),
                $this->seatAvailability->loadOccupyingSegmentsForDepartures([$departure->id]),
            )
            : $sellable;

        return [
            'sellable' => $sellable,
            'occupied_or_held' => max(0, $sellable - $available),
            'available' => $available,
        ];
    }
}
