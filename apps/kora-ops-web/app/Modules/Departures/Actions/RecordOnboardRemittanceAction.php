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
 * Déclaration d'un reversement d'espèces de la vente convoyeur (MEZ-197).
 *
 * - Reversements partiels multiples : la remise est affectée FIFO aux
 *   créances espèces ouvertes du porteur (la plus ancienne d'abord) via
 *   onboard_remittance_allocations ; le solde de chaque créance reste
 *   dérivé du journal, jamais stocké.
 * - Un montant supérieur à ce qui reste à déclarer est refusé (422) : pas
 *   de reversement « en trop » introuvable ensuite, et pas de double
 *   déclaration du même argent.
 * - La remise naît `declared`, pas validée : elle ne solde les créances
 *   qu'après confirmation du convoyeur ET de l'agence
 *   (ConfirmOnboardRemittanceAction). Tant qu'elle est déclarée, elle
 *   immobilise le montant (`availableAmount`) sans éteindre la dette.
 * - Deux porteurs possibles : un convoyeur (créance personnelle, remise
 *   nominative) ou une agence (créance d'agence, remise groupée qui solde
 *   les ventes de tous ses convoyeurs vendeurs).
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
        $scope = OnboardReceivable::query()
            ->where('holder_type', OnboardHolderType::User)
            ->where('conductor_user_id', $conductor->getKey())
            ->where('kind', OnboardReceivableKind::CashDue);

        $agencyId = $manager->agency_id;
        if ($manager->can('onboard-receivables.view-network')) {
            $agencies = (clone $scope)
                ->where('status', '!=', OnboardReceivableStatus::Settled)
                ->distinct()->pluck('agency_id');
            if ($agencies->count() > 1) {
                throw ValidationException::withMessages([
                    'conductor_uuid' => 'Plusieurs agences sont concernées. Chaque agence d’origine doit déclarer sa remise.',
                ]);
            }
            $agencyId = $agencies->first() ?? $conductor->agency_id;
        }

        abort_if($agencyId === null, 403);
        $scope->where('agency_id', $agencyId);
        abort_unless($conductor->agency_id === $agencyId || (clone $scope)->exists(), 403);

        return $this->remit(
            $manager,
            $scope,
            holder: [
                'holder_type' => OnboardHolderType::User,
                'conductor_user_id' => $conductor->getKey(),
                'agency_id' => $agencyId,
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
     * convoyeur de l'agence confondus, FIFO par ancienneté.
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

            // Ce qui peut encore être déclaré : la dette ouverte moins les
            // remises déjà déclarées en attente de confirmation.
            $totalAvailable = $receivables->sum(
                fn (OnboardReceivable $receivable): int => $receivable->availableAmount()
            );

            $totalOutstanding = $receivables->sum(
                fn (OnboardReceivable $receivable): int => $receivable->outstandingAmount()
            );

            if ($totalAvailable === 0) {
                // Distinguer « rien à reverser » de « tout est déjà déclaré
                // et attend une confirmation » : sinon l'agence croit à un
                // encaissement manquant.
                throw ValidationException::withMessages([
                    $errorField => $totalOutstanding > 0
                        ? 'Toutes les créances espèces de ce porteur sont déjà couvertes par des remises en attente de confirmation.'
                        : $emptyMessage,
                ]);
            }

            if ($amount > $totalAvailable) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant dépasse le total restant à reverser ({$totalAvailable}).",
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
                'reference' => $reference !== null ? (trim($reference) ?: null) : null,
                'status' => OnboardRemittanceStatus::Declared,
                'declared_at' => now(),
                'declared_by' => $manager->getKey(),
            ]);

            $remaining = $amount;
            $allocations = [];

            foreach ($receivables as $receivable) {
                if ($remaining <= 0) {
                    break;
                }

                $allocated = min($remaining, $receivable->availableAmount());

                if ($allocated <= 0) {
                    continue;
                }

                $remittance->allocations()->create([
                    'receivable_id' => $receivable->getKey(),
                    'amount' => $allocated,
                ]);

                $allocations[] = [
                    'receivable_uuid' => $receivable->uuid,
                    'amount' => $allocated,
                ];

                $remaining -= $allocated;
            }

            activity('onboard-sales')
                ->event('remittance_declared')
                ->performedOn($remittance)
                ->causedBy($manager)
                ->withProperties([
                    'holder_type' => $holder['holder_type']->value,
                    ...$logContext,
                    'remittance_uuid' => $remittance->uuid,
                    'amount' => $amount,
                    'currency' => $currency,
                    'allocations' => $allocations,
                    'requires_conductor_confirmation' => $holder['holder_type'] === OnboardHolderType::User,
                ])
                ->log('onboard_sale.remittance.declared');

            return [
                'remittance' => $remittance,
                'allocations' => $allocations,
            ];
        });
    }
}
