<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Double confirmation d'une remise d'espèces (MEZ-197, retour lead).
 *
 * « Une fois que l'agence encaisse, il faut que les deux puissent confirmer
 * qu'il a vraiment reçu en espèces tel montant. » Chaque partie appose sa
 * propre confirmation ; la remise ne devient `confirmed` — et ne solde donc
 * les créances — que lorsque les deux sont réunies.
 *
 * Le côté est déduit de l'identité de l'appelant, jamais d'un paramètre :
 * - convoyeur : il est le `conductor_user_id` de la remise ;
 * - agence : l'appelant détient `onboard-receivables.manage` et relève de
 *   l'agence destinataire.
 *
 * Une remise portée par une agence (caisse interne, `holder_type: agency`)
 * n'a pas de convoyeur en face : la confirmation de réception suffit.
 */
class ConfirmOnboardRemittanceAction
{
    /**
     * @return array{remittance: OnboardRemittance, side: string, settled: bool}
     *
     * @throws ValidationException
     */
    public function execute(User $actor, OnboardRemittance $remittance, ?int $confirmedAmount, ?string $note): array
    {
        return DB::transaction(function () use ($actor, $remittance, $confirmedAmount, $note): array {
            $remittance = OnboardRemittance::query()
                ->whereKey($remittance->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // L'identité est contrôlée avant l'état : un tiers ne doit pas
            // apprendre, via un 422, qu'une remise a été rejetée ou confirmée.
            $side = $this->sideOf($actor, $remittance);

            if ($side === null) {
                abort(403, 'Seuls le convoyeur concerné et son agence peuvent confirmer cette remise.');
            }

            if ($remittance->status === OnboardRemittanceStatus::Rejected) {
                throw ValidationException::withMessages([
                    'remittance' => 'Cette remise a été rejetée : elle ne peut plus être confirmée.',
                ]);
            }

            if ($remittance->status === OnboardRemittanceStatus::Confirmed) {
                return [
                    'remittance' => $remittance,
                    'side' => $side,
                    'settled' => true,
                ];
            }

            if ($confirmedAmount !== null && $confirmedAmount !== (int) $remittance->amount) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant confirmé ({$confirmedAmount}) ne correspond pas au montant déclaré ({$remittance->amount}). Signalez l'écart plutôt que de confirmer.",
                ]);
            }

            $timestamp = now();

            if ($side === 'conductor' && $remittance->conductor_confirmed_at === null) {
                $remittance->forceFill([
                    'conductor_confirmed_at' => $timestamp,
                    'conductor_confirmed_by' => $actor->getKey(),
                ]);
            }

            if ($side === 'receiver' && $remittance->receiver_confirmed_at === null) {
                $remittance->forceFill([
                    'receiver_confirmed_at' => $timestamp,
                    'receiver_confirmed_by' => $actor->getKey(),
                ]);
            }

            $awaitsConductor = $remittance->holder_type === OnboardHolderType::User
                && $remittance->conductor_confirmed_at === null;
            $awaitsReceiver = $remittance->receiver_confirmed_at === null;

            $settled = ! $awaitsConductor && ! $awaitsReceiver;

            $remittance->status = $settled
                ? OnboardRemittanceStatus::Confirmed
                : OnboardRemittanceStatus::Declared;

            $remittance->save();

            if ($settled) {
                $this->settleReceivables($remittance);
            }

            activity('onboard-sales')
                ->event($settled ? 'remittance_confirmed' : 'remittance_partially_confirmed')
                ->performedOn($remittance)
                ->causedBy($actor)
                ->withProperties([
                    'remittance_uuid' => $remittance->uuid,
                    'side' => $side,
                    'amount' => (int) $remittance->amount,
                    'holder_type' => $remittance->holder_type->value,
                    'note' => $note,
                    'settled' => $settled,
                ])
                ->log($settled ? 'onboard_sale.remittance.confirmed' : 'onboard_sale.remittance.partially_confirmed');

            return [
                'remittance' => $remittance->refresh(),
                'side' => $side,
                'settled' => $settled,
            ];
        });
    }

    /**
     * Recalcule le statut des créances couvertes : c'est ici, et seulement
     * ici, que la dette s'éteint réellement.
     */
    private function settleReceivables(OnboardRemittance $remittance): void
    {
        $receivableIds = $remittance->allocations()->pluck('receivable_id')->unique();

        OnboardReceivable::query()
            ->whereIn('id', $receivableIds)
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()
            ->get()
            ->each(function (OnboardReceivable $receivable): void {
                if ($receivable->status === OnboardReceivableStatus::Settled) {
                    return;
                }

                $receivable->update([
                    'status' => $receivable->outstandingAmount() === 0
                        ? OnboardReceivableStatus::Settled
                        : OnboardReceivableStatus::PartiallyRemitted,
                ]);
            });
    }

    /**
     * Côté que représente l'appelant, ou null s'il n'est pas partie prenante.
     */
    private function sideOf(User $actor, OnboardRemittance $remittance): ?string
    {
        if ($remittance->holder_type === OnboardHolderType::User
            && (int) $remittance->conductor_user_id === (int) $actor->getKey()) {
            return 'conductor';
        }

        if (! $actor->can('onboard-receivables.manage')) {
            return null;
        }

        if ($remittance->agency_id === null) {
            return null;
        }

        return (int) $actor->agency_id === (int) $remittance->agency_id ? 'receiver' : null;
    }
}
