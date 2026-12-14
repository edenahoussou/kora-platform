<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\Notifications\Services\OpsNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rejet d'une remise contestée (MEZ-197).
 *
 * Aucune allocation n'est supprimée : le journal garde la déclaration et
 * son motif. Comme seules les remises `confirmed` comptent dans le solde,
 * le rejet rouvre mécaniquement la dette (`availableAmount` remonte) sans
 * réécrire l'histoire.
 */
class RejectOnboardRemittanceAction
{
    public function __construct(private OpsNotifier $notifier) {}

    /**
     * @throws ValidationException
     */
    public function execute(User $actor, OnboardRemittance $remittance, string $reason): OnboardRemittance
    {
        $side = $this->sideOf($actor, $remittance);

        if ($side === null) {
            abort(403, 'Seuls le convoyeur concerné et son agence peuvent contester ce reversement convoyeur.');
        }

        if ($remittance->status !== OnboardRemittanceStatus::Declared) {
            throw ValidationException::withMessages([
                'remittance' => 'Seul un reversement convoyeur en attente de confirmation peut être rejeté.',
            ]);
        }

        $result = DB::transaction(function () use ($actor, $remittance, $reason, $side): OnboardRemittance {
            $remittance = OnboardRemittance::query()
                ->whereKey($remittance->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($remittance->status !== OnboardRemittanceStatus::Declared) {
                throw ValidationException::withMessages([
                    'remittance' => 'Seul un reversement convoyeur en attente de confirmation peut être rejeté.',
                ]);
            }

            $remittance->update([
                'status' => OnboardRemittanceStatus::Rejected,
                'rejection_reason' => trim($reason),
            ]);

            activity('onboard-sales')
                ->event('remittance_rejected')
                ->performedOn($remittance)
                ->causedBy($actor)
                ->withProperties([
                    'remittance_uuid' => $remittance->uuid,
                    'side' => $side,
                    'amount' => (int) $remittance->amount,
                    'reason' => $remittance->rejection_reason,
                ])
                ->log('onboard_sale.remittance.rejected');

            return $remittance->refresh();
        });

        $this->notifier->onboardRemittanceRejected($result, $actor);

        return $result;
    }

    private function sideOf(User $actor, OnboardRemittance $remittance): ?string
    {
        if ((int) $remittance->conductor_user_id === (int) $actor->getKey()) {
            return 'conductor';
        }

        if (! $actor->can('onboard-receivables.manage') || $remittance->agency_id === null) {
            return null;
        }

        return (int) $actor->agency_id === (int) $remittance->agency_id ? 'receiver' : null;
    }
}
