<?php

namespace App\Modules\Departures\Actions;

use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Exceptions\EarlyDepartureConfirmationRequired;
use App\Modules\Departures\Models\Departure;
use App\Modules\Settings\Settings\OperationsSettings;
use App\Modules\Wallet\Jobs\CreditDepartureLoyaltyJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChangeDepartureStatusAction
{
    /** @var array<string, array<int, DepartureStatus>> */
    private const ALLOWED_TRANSITIONS = [
        'scheduled' => [DepartureStatus::Boarding, DepartureStatus::Cancelled],
        'boarding' => [DepartureStatus::Departed, DepartureStatus::Cancelled],
        'departed' => [DepartureStatus::Arrived],
        'arrived' => [],
        'cancelled' => [],
    ];

    public function canTransition(DepartureStatus $from, DepartureStatus $to): bool
    {
        return in_array($to, self::ALLOWED_TRANSITIONS[$from->value], true);
    }

    /**
     * @param  array<string, mixed>  $attributes  Colonnes à écrire avec le statut, en une seule sauvegarde
     *                                            (ex. `departed_at`, posée avant que la notification « bus parti » ne parte).
     * @param  bool  $earlyDepartureConfirmed  Confirmation explicite de l'opérateur après alerte « départ en avance ».
     *
     * @throws EarlyDepartureConfirmationRequired
     */
    public function execute(
        Departure $departure,
        DepartureStatus $targetStatus,
        array $attributes = [],
        bool $earlyDepartureConfirmed = false,
    ): Departure {
        return DB::transaction(function () use ($departure, $targetStatus, $attributes, $earlyDepartureConfirmed): Departure {
            $departure = Departure::query()->lockForUpdate()->findOrFail($departure->id);
            $current = $departure->status;

            if (! $this->canTransition($current, $targetStatus)) {
                throw ValidationException::withMessages([
                    'status' => "Transition invalide : {$current->label()} → {$targetStatus->label()}.",
                ]);
            }

            if ($targetStatus === DepartureStatus::Departed) {
                $attributes['departed_at'] ??= now();

                $this->guardEarlyDeparture(
                    $departure,
                    CarbonImmutable::parse($attributes['departed_at']),
                    $earlyDepartureConfirmed,
                );
            }
            $departure->update(['status' => $targetStatus, ...$attributes]);

            if ($targetStatus === DepartureStatus::Arrived) {
                CreditDepartureLoyaltyJob::dispatch((int) $departure->getKey())->afterCommit();
            }

            return $departure->refresh();
        });
    }

    /**
     * Un « bus parti » déclaré bien avant l'heure programmée bascule le départ
     * en route, clôt les embarquements, ouvre une session de suivi et pousse
     * la notification « Le bus est parti ». On exige donc une confirmation
     * explicite au-delà du seuil d'avance configuré.
     */
    private function guardEarlyDeparture(
        Departure $departure,
        CarbonImmutable $attemptedAt,
        bool $earlyDepartureConfirmed,
    ): void {
        if ($earlyDepartureConfirmed) {
            return;
        }

        $threshold = app(OperationsSettings::class)->earlyDepartureMaxMinutes;
        $minutesEarly = $this->minutesEarly($departure, $attemptedAt);

        if ($minutesEarly <= $threshold) {
            return;
        }

        throw EarlyDepartureConfirmationRequired::forDeparture($departure, $attemptedAt, $threshold);
    }

    /** Minutes entre l'instant de la déclaration et l'horaire programmé (0 si à l'heure ou en retard). */
    private function minutesEarly(Departure $departure, CarbonImmutable $attemptedAt): int
    {
        $earlySeconds = $departure->scheduledDepartureAt()->getTimestamp() - $attemptedAt->getTimestamp();

        return $earlySeconds > 0 ? intdiv($earlySeconds, 60) : 0;
    }
}
