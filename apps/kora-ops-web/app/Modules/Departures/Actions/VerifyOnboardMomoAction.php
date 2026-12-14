<?php

namespace App\Modules\Departures\Actions;

use App\Models\User;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Notifications\Services\OpsNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VerifyOnboardMomoAction
{
    public function __construct(private OpsNotifier $notifier) {}

    public function execute(User $user, OnboardReceivable $receivable, OnboardMomoVerificationStatus $decision, ?string $note): OnboardReceivable
    {
        $result = DB::transaction(function () use ($user, $receivable, $decision, $note): OnboardReceivable {
            $receivable = OnboardReceivable::query()->whereKey($receivable->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($user->can('onboard-receivables.manage') && ($user->can('onboard-receivables.view-network') || ($user->agency_id !== null && $receivable->agency_id === $user->agency_id)), 403);
            if ($receivable->kind !== OnboardReceivableKind::MomoDeclared
                || $receivable->verification_status !== OnboardMomoVerificationStatus::Pending) {
                throw ValidationException::withMessages([
                    'receivable' => 'Cette créance n’est pas une déclaration Mobile Money en attente.',
                ]);
            }

            $receivable->update([
                'verification_status' => $decision,
                'verified_by' => $user->getKey(),
                'verified_at' => now(),
                'verification_note' => $note,
                // Fonds vérifiés : plus rien à récupérer. Rejeté : la créance
                // reste ouverte et visible comme anomalie (qualification de la
                // dette = règle entreprise, pas technique).
                'status' => $decision === OnboardMomoVerificationStatus::Verified
                    ? OnboardReceivableStatus::Settled
                    : $receivable->status,
            ]);

            activity('onboard-sales')
                ->event('momo_'.$decision->value)
                ->performedOn($receivable)
                ->causedBy($user)
                ->withProperties([
                    'receivable_uuid' => $receivable->uuid,
                    'payment_uuid' => $receivable->payment?->uuid,
                    'conductor_uuid' => $receivable->conductor?->uuid,
                    'amount' => (int) $receivable->amount,
                    'currency' => $receivable->currency,
                    'decision' => $decision->value,
                    'note' => $note,
                ])
                ->log('onboard_sale.momo.'.$decision->value);

            return $receivable;
        });

        if ($decision === OnboardMomoVerificationStatus::Rejected) {
            $this->notifier->onboardMomoRejected($result, $user);
        }

        return $result;
    }
}
