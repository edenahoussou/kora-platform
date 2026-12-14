<?php

namespace App\Modules\Departures\Services;

use App\Models\User;
use App\Modules\Booking\Data\ReservationChannel;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Services\DepartureStopTimeResolver;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Actions\ResolveDepartureSellabilityAction;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Exceptions\OnboardSaleException;
use App\Modules\Departures\Models\Departure;
use App\Modules\Settings\Settings\OperationsSettings;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Garde-fous de la vente convoyeur (MEZ-196/MEZ-197, révisée après le retour
 * du lead).
 *
 * Ce qu'on appelait « vente convoyeur » — vendre à un passager qui hèle le car
 * sur la route — n'existe plus : les cars ne s'arrêtent pas en cours de
 * route. Ce qui reste est un canal de vente, celui du terminal mobile, et il
 * n'est plus lié à une affectation : le convoyeur vend sur n'importe quel
 * départ vendable, exactement comme un agent d'agence au comptoir.
 *
 * Fenêtre de vente : l'union des règles guichet et convoyeur.
 *  - `scheduled` tant que la vente en ligne est ouverte (cutoff, retard,
 *    tarif ponctuel) — délégué à ResolveDepartureSellabilityAction, pour
 *    qu'un départ ne soit jamais vendable ici et fermé au comptoir ;
 *  - `boarding` et `departed` : c'est le seul apport du canal mobile, la
 *    vente en ligne étant déjà fermée ;
 *  - `arrived` et `cancelled` : plus vendables nulle part.
 */
class OnboardSaleGuard
{
    /**
     * Statuts propres à la vente convoyeur, en plus de la vente en ligne ouverte.
     *
     * @var list<string>
     */
    public const TERRAIN_ONLY_STATUSES = [
        DepartureStatus::Boarding->value,
        DepartureStatus::Departed->value,
    ];

    public function __construct(
        private ResolveDepartureSellabilityAction $sellability,
        private DepartureStopTimeResolver $stopTimeResolver,
    ) {}

    /**
     * L'appelant doit porter `onboard-sales.create` (convoyeur, agent ou
     * chef d'agence) et le départ ne doit pas être annulé. Aucune
     * affectation nominative n'est exigée.
     *
     * @throws OnboardSaleException
     */
    public function assertSeller(?User $user, Departure $departure): User
    {
        $this->assertEnabled();

        if (! $user instanceof User || ! $user->can('onboard-sales.create')) {
            throw OnboardSaleException::saleNotAuthorized();
        }

        if ($departure->status === DepartureStatus::Cancelled) {
            throw OnboardSaleException::departureNotSellable();
        }

        return $user;
    }

    /**
     * Paramètre de vente convoyeur.
     * Le flag coupe la vente ; le suivi financier des créances reste
     * accessible à la direction pour solder l'existant.
     *
     * @throws OnboardSaleException
     */
    public function assertEnabled(): void
    {
        if (! app(OperationsSettings::class)->onboardSalesEnabled) {
            throw OnboardSaleException::featureDisabled();
        }
    }

    /**
     * Le départ doit être vendable : soit la vente en ligne est encore
     * ouverte, soit le bus est en embarquement ou en route.
     *
     * @throws OnboardSaleException
     */
    public function assertSellable(Departure $departure): void
    {
        $status = $departure->status->value;

        if (in_array($status, self::TERRAIN_ONLY_STATUSES, true)) {
            return;
        }

        if ($status === DepartureStatus::Scheduled->value && $this->sellability->handle($departure)->isSellable) {
            return;
        }

        throw OnboardSaleException::departureNotSellable();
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
     * La réservation doit être une vente convoyeur créée sur CE départ :
     * sinon un vendeur pourrait modifier la réservation d'un autre trajet
     * (voire d'un autre canal) en devinant l'UUID.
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
