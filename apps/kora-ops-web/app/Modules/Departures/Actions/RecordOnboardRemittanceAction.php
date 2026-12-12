<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enregistrement d'un reversement d'espèces du convoyeur (MEZ-197).
 *
 * - Reversements partiels multiples : la remise est affectée FIFO aux
 *   créances espèces ouvertes du convoyeur (la plus ancienne d'abord) via
 *   onboard_remittance_allocations ; le solde de chaque créance reste
 *   dérivé du journal, jamais stocké.
 * - Un montant supérieur au total restant dû est refusé (422) : pas de
 *   reversement « en trop » introuvable ensuite.
 * - Au MVP, la réception par le responsable vaut validation : la remise
 *   naît `validated` avec received_by = l'appelant, dans la même
 *   transaction que les allocations.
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
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Le montant du reversement doit être strictement positif.',
            ]);
        }

        return DB::transaction(function () use ($manager, $conductor, $amount, $reference): array {
            $receivables = OnboardReceivable::query()
                ->where('conductor_user_id', $conductor->getKey())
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
                    'conductor_uuid' => 'Ce convoyeur n’a aucune créance espèces en attente.',
                ]);
            }

            if ($amount > $totalOutstanding) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant dépasse le total restant à reverser ({$totalOutstanding}).",
                ]);
            }

            $currency = $receivables->first()->currency;

            $remittance = OnboardRemittance::query()->create([
                'conductor_user_id' => $conductor->getKey(),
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
                    'conductor_uuid' => $conductor->uuid,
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
