<?php

namespace App\Modules\Departures\Services;

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Exceptions\OnboardSaleException;
use App\Modules\Departures\Models\Departure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Garde-fous de la vente à bord (MEZ-196/MEZ-197) : tout endpoint
 * `ops/departures/{departure}/sale/*` passe par ici avant de toucher au
 * moteur de vente existant. La fenêtre de vente EN LIGNE
 * (ResolveDepartureSellabilityAction, statut scheduled + cutoff) ne
 * s'applique pas : la vente à bord existe précisément quand elle est
 * fermée. Les règles propres au canal sont donc portées ici.
 */
class OnboardSaleGuard
{
    /**
     * Statuts sur lesquels la vente à bord est ouverte : embarquement en
     * cours ou bus en route. Un départ encore programmé se vend par les
     * canaux classiques ; arrivé ou annulé ne se vend plus nulle part.
     *
     * @var list<string>
     */
    public const SELLABLE_STATUSES = [
        DepartureStatus::Boarding->value,
        DepartureStatus::Departed->value,
    ];

    public function __construct(
        private CrewDepartureScope $crewScope,
        private DepartureStopTimeResolver $stopTimeResolver,
    ) {}

    /**
     * L'appelant doit être un membre d'équipage affecté au départ avec la
     * permission `onboard-sales.create` (convoyeur).
     *
     * @throws OnboardSaleException
     */
    public function assertCrewMember(?User $user, Departure $departure): User
    {
        $this->assertEnabled();

        if (! $user instanceof User || ! $this->crewScope->canSellOnboard($user, $departure)) {
            throw OnboardSaleException::notAssigned();
        }

        return $user;
    }

    /**
     * Feature flag de la vente à bord (MEZ-197) : désactivée par défaut
     * (`kora.departures.onboard_sales_enabled`). Le flag coupe la vente ;
     * le suivi financier des créances reste accessible à la direction
     * pour solder l'existant.
     *
     * @throws OnboardSaleException
     */
    public function assertEnabled(): void
    {
        if (! config('kora.departures.onboard_sales_enabled', false)) {
            throw OnboardSaleException::featureDisabled();
        }
    }

    /**
     * Le départ doit être dans un état où la vente à bord a du sens.
     *
     * @throws OnboardSaleException
     */
    public function assertSellable(Departure $departure): void
    {
        if (! in_array($departure->status->value, self::SELLABLE_STATUSES, true)) {
            throw OnboardSaleException::departureNotSellable();
        }
    }

    /**
     * Le segment demandé doit appartenir au trajet du départ et respecter
     * le sens de circulation (l'origine avant la destination).
     *
     * @throws OnboardSaleException
     */
    public function assertSegment(Departure $departure, Stop $originStop, Stop $destinationStop): void
    {
        $tripStops = $this->tripStops($departure);
        $onTrip = fn (Stop $stop): bool => $tripStops->contains('id', $stop->id);

        if (! $onTrip($originStop) || ! $onTrip($destinationStop)) {
            throw OnboardSaleException::invalidSegment('Les arrêts demandés ne font pas partie du trajet de ce départ.');
        }

        if ($originStop->id === $destinationStop->id
            || $this->stopTimeResolver->circulationIndexOf($departure, $originStop) >= $this->stopTimeResolver->circulationIndexOf($departure, $destinationStop)) {
            throw OnboardSaleException::invalidSegment('L\'arrêt de montée doit précéder l\'arrêt de descente dans le sens de circulation.');
        }
    }

    /**
     * Arrêts du départ dans le sens de circulation réel (stop_times quand
     * ils existent — l'aller-retour inverse l'ordre canonique de la ligne).
     *
     * @return EloquentCollection<int, Stop>
     */
    public function tripStops(Departure $departure): EloquentCollection
    {
        $departure->loadMissing(['line.stops']);

        return $departure->tripStops()->values();
    }

    /**
     * La réservation doit être une vente à bord créée sur CE départ :
     * sinon un convoyeur pourrait modifier la réservation d'un autre
     * trajet (voire d'un autre canal) en devinant l'UUID.
     *
     * @throws OnboardSaleException
     */
    public function assertReservationOnDeparture(Departure $departure, Reservation $reservation): void
    {
        $belongs = $reservation->channel === ReservationChannel::Onboard
            && $departure->reservationSegments()
                ->where('reservation_id', $reservation->getKey())
                ->exists();

        if (! $belongs) {
            throw OnboardSaleException::reservationNotOnThisDeparture();
        }
    }
}
