<?php

namespace App\Modules\Cash\Services;

use App\Models\User;
use App\Modules\Departures\Data\OnboardMomoVerificationStatus;
use App\Modules\Departures\Data\OnboardReceivableKind;
use App\Modules\Departures\Data\OnboardReceivableStatus;
use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Http\Resources\OnboardRemittanceResource;
use App\Modules\Departures\Models\OnboardReceivable;
use App\Modules\Departures\Models\OnboardRemittance;
use App\Modules\IdentityAccess\Models\Agency;

final class CashSupervision
{
    /**
     * Données du panneau « reversements convoyeurs » de l'écran Caisse :
     * dettes espèces et MoMo par convoyeur, reversements récents et
     * déclarations Mobile Money en attente de vérification. Léger : seules
     * les créances non soldées sont chargées.
     *
     * @return array{canManage: bool, canReceive: bool, agencies: list<array{uuid: string, name: string}>, conductors: list<array<string, mixed>>, remittances: list<array<string, mixed>>, momoPending: list<array<string, mixed>>}|null
     */
    public function board(User $user): ?array
    {
        $agencyIds = $this->agencyIdsFor($user);
        if ($agencyIds === null) {
            return null;
        }

        $network = $user->can('onboard-receivables.view-network');

        $receivables = OnboardReceivable::query()
            ->whereIn('agency_id', $agencyIds)
            ->where(function ($query): void {
                $query->where(fn ($q) => $q->where('kind', OnboardReceivableKind::CashDue->value)->where('status', '!=', 'settled'))
                    ->orWhere(fn ($q) => $q->where('kind', OnboardReceivableKind::MomoDeclared->value)
                        ->where(fn ($qq) => $qq->whereNull('verified_at')
                            ->orWhere('verification_status', OnboardMomoVerificationStatus::Rejected->value)));
            })
            ->with(['conductor:id,uuid,name', 'agency:id,uuid,name', 'payment:id,uuid,provider_reference', 'allocations.remittance'])
            ->get();

        $conductors = [];
        $momoPending = [];
        foreach ($receivables as $receivable) {
            $conductor = $receivable->conductor;
            if ($conductor === null) {
                continue;
            }

            $key = $receivable->agency?->uuid.'/'.$conductor->uuid;
            $conductors[$key] ??= [
                'uuid' => $conductor->uuid,
                'name' => $conductor->name,
                'agency' => $receivable->agency?->name,
                'agencyUuid' => $receivable->agency?->uuid,
                'cashDue' => 0,
                'cashPending' => 0,
                'momoPending' => 0,
                'momoRejected' => 0,
                'receivables' => 0,
            ];

            if ($receivable->kind === OnboardReceivableKind::CashDue) {
                $remitted = $receivable->allocations
                    ->filter(fn ($allocation) => $allocation->remittance?->status === OnboardRemittanceStatus::Confirmed)
                    ->sum('amount');
                $declared = $receivable->allocations
                    ->filter(fn ($allocation) => $allocation->remittance?->status === OnboardRemittanceStatus::Declared)
                    ->sum('amount');
                $outstanding = max(0, (int) $receivable->amount - (int) $remitted);
                $conductors[$key]['cashDue'] += $outstanding;
                $conductors[$key]['cashPending'] += min((int) $declared, $outstanding);
                $conductors[$key]['receivables'] += $outstanding > 0 ? 1 : 0;
            } else {
                $rejected = $receivable->verification_status === OnboardMomoVerificationStatus::Rejected;
                if ($rejected) {
                    $conductors[$key]['momoRejected'] += (int) $receivable->amount;
                } else {
                    $conductors[$key]['momoPending'] += (int) $receivable->amount;
                    $momoPending[] = [
                        'uuid' => $receivable->uuid,
                        'conductor' => ['uuid' => $conductor->uuid, 'name' => $conductor->name],
                        'agency' => $receivable->agency?->name,
                        'amount' => (int) $receivable->amount,
                        'currency' => $receivable->currency,
                        'reference' => $receivable->payment?->provider_reference,
                        'created_at' => $receivable->created_at?->toIso8601String(),
                    ];
                }
            }
        }

        $remittances = OnboardRemittance::query()
            ->whereIn('agency_id', $agencyIds)
            ->with(['conductor:id,uuid,name', 'agency:id,uuid,name', 'declarer:id,uuid,name', 'conductorConfirmer:id,name', 'receiverConfirmer:id,name'])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn (OnboardRemittance $remittance): array => OnboardRemittanceResource::make($remittance)->resolve())
            ->values()
            ->all();
        $remittances = array_values($remittances);

        usort($momoPending, fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));
        $momoPending = array_slice($momoPending, 0, 30);

        $conductors = array_values($conductors);
        usort($conductors, fn (array $a, array $b): int => ($b['cashDue'] + $b['momoPending']) <=> ($a['cashDue'] + $a['momoPending']));

        $agencies = Agency::query()->when(! $network, fn ($q) => $q->whereKey($user->agency_id))->orderBy('name')->get(['uuid', 'name'])
            ->map(fn (Agency $agency): array => ['uuid' => $agency->uuid, 'name' => $agency->name])
            ->values()
            ->all();

        return [
            'canManage' => $user->can('onboard-receivables.manage'),
            'canReceive' => $user->can('onboard-receivables.receive-cash'),
            'agencies' => array_values($agencies),
            'conductors' => $conductors,
            'remittances' => $remittances,
            'momoPending' => $momoPending,
        ];
    }

    /**
     * Nombre d'actions en attente sur les reversements convoyeurs (badge menu).
     *
     * @return int|null null si l'utilisateur n'a pas accès au panneau.
     */
    public function pendingActionsCount(User $user): ?int
    {
        $agencyIds = $this->agencyIdsFor($user);
        if ($agencyIds === null) {
            return null;
        }

        $declaredRemittances = OnboardRemittance::query()
            ->whereIn('agency_id', $agencyIds)
            ->where('status', OnboardRemittanceStatus::Declared->value)
            ->count();

        $pendingMomo = OnboardReceivable::query()
            ->whereIn('agency_id', $agencyIds)
            ->where('kind', OnboardReceivableKind::MomoDeclared->value)
            ->whereNull('verified_at')
            ->where(function ($query): void {
                $query->whereNull('verification_status')
                    ->orWhere('verification_status', '!=', OnboardMomoVerificationStatus::Rejected->value);
            })
            ->count();

        $conductorsWithCashDue = OnboardReceivable::query()
            ->whereIn('agency_id', $agencyIds)
            ->where('kind', OnboardReceivableKind::CashDue->value)
            ->where('status', '!=', OnboardReceivableStatus::Settled->value)
            ->distinct()
            ->count('conductor_user_id');

        return $declaredRemittances + $pendingMomo + $conductorsWithCashDue;
    }

    /**
     * @return list<int>|null
     */
    private function agencyIdsFor(User $user): ?array
    {
        $network = $user->can('onboard-receivables.view-network');
        if (! $network && ! ($user->agency_id !== null && $user->can('onboard-receivables.view'))) {
            return null;
        }

        if ($network) {
            /** @var list<int> $ids */
            $ids = array_values(Agency::query()->orderBy('id')->pluck('id')->all());

            return $ids;
        }

        /** @var int $agencyId */
        $agencyId = $user->agency_id;

        return [$agencyId];
    }
}
