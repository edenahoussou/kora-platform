<?php

namespace App\Modules\Departures\Exceptions;

use App\Modules\Departures\Models\Departure;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Refus d'un « bus parti » déclaré trop tôt par rapport à l'heure programmée.
 *
 * Le terminal et l'écran web reçoivent le même payload : le code stable
 * (`early_departure_requires_confirmation`) et l'écart mesuré, pour afficher
 * une alerte précise puis rejouer la requête avec
 * `early_departure_confirmed: true` après validation de l'opérateur.
 *
 * Aucun effet de bord n'est produit : la transition n'est pas écrite, aucune
 * notification n'est poussée, aucune session de suivi n'est ouverte et aucun
 * passager ne passe en no-show.
 */
class EarlyDepartureConfirmationRequired extends RuntimeException
{
    public const string CODE = 'early_departure_requires_confirmation';

    private function __construct(
        private readonly CarbonImmutable $scheduledAt,
        private readonly CarbonImmutable $attemptedAt,
        private readonly int $minutesEarly,
        private readonly int $thresholdMinutes,
        private readonly string $timezone,
    ) {
        parent::__construct(sprintf(
            'Départ prévu à %s, il est %s : %d minutes d\'avance, au-delà du seuil de %d minutes. Confirmez explicitement le départ en avance.',
            $scheduledAt->setTimezone($timezone)->format('H:i'),
            $attemptedAt->setTimezone($timezone)->format('H:i'),
            $minutesEarly,
            $thresholdMinutes,
        ));
    }

    public static function forDeparture(
        Departure $departure,
        CarbonImmutable $attemptedAt,
        int $thresholdMinutes,
    ): self {
        $scheduledAt = CarbonImmutable::instance($departure->scheduledDepartureAt());
        $timezone = (string) ($departure->departure_timezone ?? config('app.timezone'));

        $earlySeconds = $scheduledAt->getTimestamp() - $attemptedAt->getTimestamp();
        $minutesEarly = $earlySeconds > 0 ? intdiv($earlySeconds, 60) : 0;

        return new self($scheduledAt, $attemptedAt, $minutesEarly, $thresholdMinutes, $timezone);
    }

    public function minutesEarly(): int
    {
        return $this->minutesEarly;
    }

    public function thresholdMinutes(): int
    {
        return $this->thresholdMinutes;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => self::CODE,
                'message' => $this->getMessage(),
                'scheduled_at' => $this->scheduledAt->toISOString(),
                'attempted_at' => $this->attemptedAt->toISOString(),
                'minutes_early' => $this->minutesEarly,
                'threshold_minutes' => $this->thresholdMinutes,
            ],
        ], 422);
    }
}
