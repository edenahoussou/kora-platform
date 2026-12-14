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

    public function channel(User $user): ReservationChannel
    {
        if ($user->agency_id !== null) {
            if ($user->hasAnyRole(['agency_agent', 'agency_manager'])) {
                if ($user->can('terminal-counter.create') && $user->can('counter-sales.create')) {
                    return ReservationChannel::Counter;
                }
            } elseif ($user->hasRole('conductor') && $user->can('onboard-sales.create')) {
                return ReservationChannel::Onboard;
            }
        }
        throw OnboardSaleException::saleNotAuthorized();
    }

    public function assertSeller(?User $user, Departure $departure): User
    {
        if (! $user) {
            throw OnboardSaleException::saleNotAuthorized();
        }
        $settings = app(OperationsSettings::class);
        if (! ($this->channel($user) === ReservationChannel::Counter ? $settings->terminalCounterEnabled : $settings->onboardSalesEnabled)) {
            throw OnboardSaleException::featureDisabled();
        }
        if ($departure->status === DepartureStatus::Cancelled) {
            throw OnboardSaleException::departureNotSellable();
        }

        return $user;
    }

    public function assertSellable(Departure $departure, User $user): void
    {
        if ($this->channel($user) === ReservationChannel::Onboard && in_array($departure->status->value, self::TERRAIN_ONLY_STATUSES, true)) {
            return;
        }
        if ($departure->status === DepartureStatus::Scheduled && $this->sellability->handle($departure)->isSellable) {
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
    public function assertReservationOnDeparture(Departure $departure, Reservation $reservation, User $user): void
    {
        $belongs = $reservation->channel === $this->channel($user)
            && $departure->reservationSegments()
                ->where('reservation_id', $reservation->getKey())
                ->exists();

        if (! $belongs) {
            throw OnboardSaleException::reservationNotOnThisDeparture();
        }
    }
}
