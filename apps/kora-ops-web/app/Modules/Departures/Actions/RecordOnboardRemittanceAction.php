<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardHolderType;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enregistrement d'un reversement d'espèces de la vente terrain (MEZ-197).
 *
 * - Reversements partiels multiples : la remise est affectée FIFO aux
 *   créances espèces ouvertes du porteur (la plus ancienne d'abord) via
 *   onboard_remittance_allocations ; le solde de chaque créance reste
 *   dérivé du journal, jamais stocké.
 * - Un montant supérieur au total restant dû est refusé (422) : pas de
 *   reversement « en trop » introuvable ensuite.
 * - Au MVP, la réception par le responsable vaut validation : la remise
 *   naît `validated` avec received_by = l'appelant, dans la même
 *   transaction que les allocations.
 * - Deux porteurs possibles : un convoyeur (créance personnelle, remise
 *   nominative) ou une agence (créance d'agence, remise groupée qui solde
 *   les ventes de tous ses vendeurs terrain).
 */
class RecordOnboardRemittanceAction
{
    /**
     * @return array{remittance: OnboardRemittance, allocations: array<int, array{receivable_uuid: string, amount: int}>}
     *
     * @throws ValidationException
     */
    public function execute(User $manager, User $conductor, int $amount, ?string $reference): array
    {
        return $this->remit(
            $manager,
            OnboardReceivable::query()
                ->where('holder_type', OnboardHolderType::User->value)
                ->where('conductor_user_id', $conductor->getKey()),
            holder: [
                'holder_type' => OnboardHolderType::User,
                'conductor_user_id' => $conductor->getKey(),
                'agency_id' => $conductor->agency_id,
            ],
            amount: $amount,
            reference: $reference,
            errorField: 'conductor_uuid',
            emptyMessage: 'Ce convoyeur n’a aucune créance espèces en attente.',
            logContext: ['conductor_uuid' => $conductor->uuid],
        );
    }

    /**
     * Reversement des créances portées par une agence : tous les vendeurs
     * terrain de l'agence confondus, FIFO par ancienneté.
     *
     * @return array{remittance: OnboardRemittance, allocations: array<int, array{receivable_uuid: string, amount: int}>}
     *
     * @throws ValidationException
     */
    public function executeForAgency(User $manager, Agency $agency, int $amount, ?string $reference): array
    {
        return $this->remit(
            $manager,
            OnboardReceivable::query()
                ->where('holder_type', OnboardHolderType::Agency->value)
                ->where('agency_id', $agency->getKey()),
            holder: [
                'holder_type' => OnboardHolderType::Agency,
                'conductor_user_id' => $manager->getKey(),
                'agency_id' => $agency->getKey(),
            ],
            amount: $amount,
            reference: $reference,
            errorField: 'agency_uuid',
            emptyMessage: 'Cette agence n’a aucune créance espèces en attente.',
            logContext: ['agency_uuid' => $agency->uuid],
        );
    }

    /**
     * @param  Builder<OnboardReceivable>  $scope
     * @param  array{holder_type: OnboardHolderType, conductor_user_id: int, agency_id: int|null}  $holder
     * @param  array<string, string>  $logContext
     * @return array{remittance: OnboardRemittance, allocations: array<int, array{receivable_uuid: string, amount: int}>}
     *
     * @throws ValidationException
     */
    private function remit(
        User $manager,
        Builder $scope,
        array $holder,
        int $amount,
        ?string $reference,
        string $errorField,
        string $emptyMessage,
        array $logContext,
    ): array {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Le montant du reversement doit être strictement positif.',
            ]);
        }

        return DB::transaction(function () use ($manager, $scope, $holder, $amount, $reference, $errorField, $emptyMessage, $logContext): array {
            $receivables = $scope
                ->where('kind', OnboardReceivableKind::CashDue->value)
                ->whereIn('status', [
                    OnboardReceivableStatus::Pending->value,
                    OnboardReceivableStatus::PartiallyRemitted->value,
                ])
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $totalOutstanding = $receivables->sum(fn (OnboardReceivable $receivable): int => $receivable->outstandingAmount());

            if ($totalOutstanding === 0) {
                throw ValidationException::withMessages([
                    $errorField => $emptyMessage,
                ]);
            }

            if ($amount > $totalOutstanding) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant dépasse le total restant à reverser ({$totalOutstanding}).",
                ]);
            }

            $currency = $receivables->first()->currency;

            $remittance = OnboardRemittance::query()->create([
                'holder_type' => $holder['holder_type'],
                'conductor_user_id' => $holder['conductor_user_id'],
                'agency_id' => $holder['agency_id'],
                'received_by' => $manager->getKey(),
                'amount' => $amount,
                'currency' => $currency,
                'reference' => $reference !== null ? trim($reference) ?: null : null,
                'status' => OnboardRemittanceStatus::Validated,
            ]);

            $remaining = $amount;
            $allocations = [];

            foreach ($receivables as $receivable) {
                if ($remaining <= 0) {
                    break;
                }

                $allocated = min($remaining, $receivable->outstandingAmount());
                $remittance->allocations()->create([
                    'receivable_id' => $receivable->getKey(),
                    'amount' => $allocated,
                ]);

                $allocations[] = [
                    'receivable_uuid' => $receivable->uuid,
                    'amount' => $allocated,
                ];

                $remaining -= $allocated;

                $receivable->refresh();
                $receivable->update([
                    'status' => $receivable->outstandingAmount() === 0
                        ? OnboardReceivableStatus::Settled
                        : OnboardReceivableStatus::PartiallyRemitted,
                ]);
            }

            activity('onboard-sales')
                ->event('remittance_recorded')
                ->performedOn($remittance)
                ->causedBy($manager)
                ->withProperties([
                    'holder_type' => $holder['holder_type']->value,
                    ...$logContext,
                    'remittance_uuid' => $remittance->uuid,
                    'amount' => $amount,
                    'currency' => $currency,
                    'allocations' => $allocations,
                ])
                ->log('onboard_sale.remittance.recorded');

            return [
                'remittance' => $remittance,
                'allocations' => $allocations,
            ];
        });
    }
}
