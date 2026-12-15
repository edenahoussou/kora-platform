<?php

namespace App\Modules\Cash\Http\Controllers;

use App\Models\User;
use App\Modules\Cash\Models\CashLedger;
use App\Modules\Cash\Models\CashRegister;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Cash\Services\CashRegisterBalance;
use App\Modules\Payments\Models\AgencyPaymentAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use stdClass;

trait SerializesCash
{
    /** @return array<string, mixed>|null  */
    private function serializeSession(?CashSession $session): ?array
    {
        if ($session === null) {
            return null;
        }

        return [
            'uuid' => $session->uuid,
            'isOpen' => $session->status->value === 'open',
            'isStale' => $session->status->value === 'open'
                && $session->business_date->toDateString() < now()->toDateString(),
            'isLateClosing' => $session->closed_at !== null
                && $session->closed_at->toDateString() > $session->business_date->toDateString(),
            'isForced' => $session->force_closed_at !== null,
            'canOpen' => false,
            'totalCash' => (int) $session->total_cash,
            'totalMobileMoney' => (int) $session->total_mobile_money,
            'businessDate' => $session->business_date->toDateString(),
            'status' => $session->status->value,
            'openedAt' => $session->opened_at?->toISOString(),
            'submittedAt' => $session->submitted_at?->toISOString(),
            'closedAt' => $session->closed_at?->toISOString(),
            'approvedAt' => $session->approved_at?->toISOString(),
            'approvedByName' => $session->approvedBy?->name,
            'forceClosedAt' => $session->force_closed_at?->toISOString(),
            'forceClosedByName' => $session->forceClosedBy?->name,
            'closingComment' => $session->closing_comment,
            'agentName' => $session->agent?->name,
            'agencyName' => $session->agency?->name,
            'cashRegister' => $session->cashRegister ? [
                'uuid' => $session->cashRegister->uuid,
                'code' => $session->cashRegister->code,
                'label' => $session->cashRegister->label,
            ] : null,
            'ledgers' => $session->ledgers->map(fn ($ledger): array => [
                'uuid' => $ledger->uuid,
                'kind' => $ledger->kind->value,
                'status' => $ledger->status->value,
                'openingBalance' => (int) $ledger->opening_balance,
                'inflows' => (int) $ledger->inflows,
                'outflows' => (int) $ledger->outflows,
                'movementCount' => (int) $ledger->movements_count,
                'expectedBalance' => (int) $ledger->expected_balance,
                'actualBalance' => $ledger->actual_balance,
                'variance' => $ledger->variance,
                'account' => $ledger->agencyPaymentAccount ? [
                    'uuid' => $ledger->agencyPaymentAccount->uuid,
                    'network' => $ledger->agencyPaymentAccount->network->value,
                    'label' => $ledger->agencyPaymentAccount->label,
                    'accountIdentifier' => $this->maskAccountIdentifier($ledger->agencyPaymentAccount->account_identifier),
                ] : null,
                'openingMedia' => $this->serializeLedgerMedia($ledger, 'opening-evidence'),
                'closingMedia' => $this->serializeLedgerMedia($ledger, 'closing-evidence'),
            ])->values()->all(),

        ];
    }

    /** @return array<string, mixed>|null */
    private function serializeSessionDetail(?CashSession $session, User $user): ?array
    {
        if ($session === null) {
            return null;
        }

        $serialized = $this->serializeSession($session);
        if ($serialized === null) {
            return null;
        }

        $serialized['permissions'] = [
            'canApproveVariance' => Gate::allows('approveVariance', $session),
            'canForceClose' => Gate::allows('forceClose', $session),
            'canApproveMovement' => $user->can('cash.transfer.approve'),
        ];

        return $serialized;
    }

    /**
     * Soldes théoriques persistants de l'agence, visibles même sans session
     * ouverte : dernier état déclaré + mouvements publiés par caisse et compte.
     *
     * @return array<string, mixed>|null
     */
    private function serializeBalances(User $user, CashRegisterBalance $balances): ?array
    {
        if ($user->agency_id === null) {
            return null;
        }

        $registers = CashRegister::query()
            ->where('agency_id', $user->agency_id)
            ->where('status', 'active')
            ->orderBy('code')
            ->get();
        $accounts = AgencyPaymentAccount::query()
            ->where('agency_id', $user->agency_id)
            ->orderBy('network')
            ->orderBy('label')
            ->get();

        $cash = $registers->sum(fn (CashRegister $register): int => $balances->published($register));
        $mobileMoney = $accounts->sum(fn (AgencyPaymentAccount $account): int => $balances->mobileMoneyPublished($account));

        return [
            'cash' => $cash,
            'mobileMoney' => $mobileMoney,
            'global' => $cash + $mobileMoney,
            'registers' => $registers->map(fn (CashRegister $register): array => [
                'uuid' => $register->uuid,
                'code' => $register->code,
                'label' => $register->label,
                'kind' => $register->kind->value,
                'published' => $balances->published($register),
                'reserved' => $balances->reserved($register),
                'available' => $balances->available($register),
            ])->values()->all(),
            'accounts' => $accounts->map(fn (AgencyPaymentAccount $account): array => [
                'uuid' => $account->uuid,
                'network' => $account->network->value,
                'label' => $account->label,
                'status' => $account->status,
                'accountIdentifier' => $this->maskAccountIdentifier($account->account_identifier),
                'balance' => $balances->mobileMoneyPublished($account),
            ])->values()->all(),
        ];
    }

    /** @return array<int, array{uuid: string, name: string}> */
    private function filterAgents(User $user): array
    {
        $query = User::query()->orderBy('name');

        if (! $user->can('cash.view-network') && $user->agency_id !== null) {
            $query->where('agency_id', $user->agency_id);
        }

        return array_values($query->get(['uuid', 'name'])
            ->map(fn (User $agent): array => ['uuid' => $agent->uuid, 'name' => $agent->name])
            ->all());
    }

    /** @return list<array<string, mixed>> */
    private function serializeAccounts(?int $agencyId): array
    {
        if ($agencyId === null) {
            return [];
        }

        return array_values(AgencyPaymentAccount::query()
            ->where('agency_id', $agencyId)
            ->where('status', 'active')
            ->orderBy('network')
            ->orderBy('label')
            ->get()
            ->map(fn (AgencyPaymentAccount $account): array => [
                'uuid' => $account->uuid,
                'network' => $account->network->value,
                'label' => $account->label,
                'accountIdentifier' => $this->maskAccountIdentifier($account->account_identifier),
            ])->values()->all());
    }

    /** @return array<int, array{uuid: string, code: string, label: string}> */
    private function serializeRegisters(User $user): array
    {
        if ($user->agency_id === null) {
            return [];
        }

        return CashRegister::query()
            ->where('agency_id', $user->agency_id)
            ->where('kind', 'counter')
            ->where('status', 'active')
            ->where(function ($query) use ($user): void {
                $query->whereDoesntHave('authorizedUsers')
                    ->orWhereHas('authorizedUsers', fn ($users) => $users->whereKey($user->getKey()));
            })
            ->orderBy('code')
            ->get()
            ->map(fn (CashRegister $register): array => [
                'uuid' => $register->uuid,
                'code' => $register->code,
                'label' => $register->label,
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function serializeLedgerMedia(CashLedger $ledger, string $collection): array
    {
        return array_values($ledger->getMedia($collection)
            ->map(fn (Media $media): array => $this->serializeMedia($media))->values()->all());
    }

    /**
     * Ligne du journal unifié : mouvement financier ou événement de
     * cycle de vie (ouverture, soumission, clôture, approbation).
     *
     * @return array<string, mixed>
     */
    private function serializeOperation(stdClass $row): array
    {
        return [
            'key' => implode('-', [$row->kind, $row->uuid, $row->event]),
            'uuid' => $row->uuid,
            'kind' => $row->kind,
            'event' => $row->event,
            'direction' => $row->direction,
            'status' => $row->status,
            'amount' => $row->amount === null ? null : (int) $row->amount,
            'reference' => $row->reference,
            'occurredAt' => $row->occurred_at === null ? null : Carbon::parse($row->occurred_at)->toISOString(),
            'sessionUuid' => $row->session_uuid,
            'businessDate' => mb_substr((string) $row->business_date, 0, 10),
            'agentName' => $row->agent_name,
            'channel' => $row->channel,
            'destinationLabel' => $row->destination_label,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeMedia(Media $media): array
    {
        $isImage = str_starts_with((string) $media->mime_type, 'image/');

        return [
            'uuid' => $media->uuid,
            'name' => $media->name,
            'mimeType' => $media->mime_type,
            'size' => (int) $media->size,
            'createdAt' => $media->created_at?->toISOString(),
            'url' => route('cash.media', ['mediaUuid' => $media->uuid]),
            'thumbUrl' => $isImage ? route('cash.media', ['mediaUuid' => $media->uuid, 'conversion' => 'thumb']) : null,
            'previewUrl' => $isImage ? route('cash.media', ['mediaUuid' => $media->uuid, 'conversion' => 'preview']) : null,
        ];
    }

    private function maskAccountIdentifier(string $identifier): string
    {
        $length = mb_strlen($identifier);

        return $length <= 4 ? $identifier : str_repeat('•', $length - 4).mb_substr($identifier, -4);
    }
}
