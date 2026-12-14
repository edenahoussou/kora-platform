<?php

namespace App\Modules\Cash\Http\Controllers;

use App\Modules\Cash\Services\CashJournalQuery;
use App\Modules\Cash\Services\CashSupervision;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CashSupervisionController
{
    public function index(Request $request, CashSupervision $report, CashJournalQuery $journal): Response|StreamedResponse
    {
        $user = $request->user();
        $filters = array_filter($request->validate(['agency' => 'nullable|uuid', 'seller' => 'nullable|uuid', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'channel' => 'nullable|in:onboard,counter,ops', 'support' => 'nullable|in:p501,web,unknown,passenger_app', 'nature' => 'nullable|in:mouvement,suivi', 'status' => 'nullable|string|max:32', 'q' => 'nullable|string|max:100', 'tab' => 'nullable|in:overview,journal,people,debts,momo,remittances,sales']));
        $data = $report->report($user, $filters);
        $tab = $filters['tab'] ?? 'overview';
        $all = collect($data['rows']);
        $activity = $all->reject(fn ($row) => $row['opening'] ?? false);
        $sales = $activity->filter(fn ($row) => isset($row['payment']));
        $rows = match ($tab) {
            'people' => collect($data['people']),
            'debts' => $all->where('type', 'Espèces convoyeur'),
            'momo' => $all->where('type', 'MoMo convoyeur'),
            'remittances' => $all->where('type', 'Reversement'),
            'sales' => $sales,
            default => $activity,
        };
        foreach (['nature', 'status'] as $field) {
            if (isset($filters[$field])) {
                $rows = $rows->where($field, $filters[$field]);
            }
        }
        if (isset($filters['q'])) {
            $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower(implode(' ', $row)), mb_strtolower($filters['q'])));
        }
        if ($request->boolean('export')) {
            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if (! $out) {
                    throw new \RuntimeException('Flux indisponible.');
                }
                $fields = ['date', 'type', 'nature', 'agency', 'name', 'author', 'channel', 'support', 'terminal', 'method', 'operator', 'amount', 'count', 'due', 'pending', 'momo', 'age', 'reference', 'status', 'tickets', 'payment', 'session', 'remittances', 'note', 'uuid'];
                fputcsv($out, ['Date', 'Opération', 'Nature', 'Agence', 'Vendeur', 'Auteur', 'Canal', 'Support', 'Terminal', 'Paiement', 'Opérateur', 'Montant', 'Billets', 'Dû', 'En attente', 'MoMo', 'Ancienneté (jours)', 'Référence', 'Statut', 'Billets et voyageurs', 'Référence paiement', 'Session', 'Reversements convoyeurs', 'Motif', 'UUID'], ';', escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, array_map(fn ($key) => is_numeric($row[$key] ?? null) ? $row[$key] : preg_replace('/^\s*[=+@-]/u', "'$0", (string) ($row[$key] ?? '')), $fields), ';', escape: '');
                }
            }, 'caisse-'.$tab.'.csv');
        }
        $session = $journal->session($user);
        $open = $session?->status->value === 'open' && $session->business_date->isToday();
        $breakdown = [];
        foreach (['agency', 'name', 'terminal', 'method'] as $key) {
            $breakdown[$key] = $sales->groupBy($key)->map(fn ($group) => ['amount' => $group->sum('amount'), 'count' => $group->sum('count')])->all();
        }
        $page = max(1, $request->integer('page', 1));

        return inertia('cash-supervision', [
            'tab' => $tab, 'filters' => $filters, 'agencies' => $data['agencies'], 'totals' => $data['totals'], 'breakdown' => $breakdown,
            'rows' => $rows->forPage($page, 25)->values()->all(), 'total' => $rows->count(), 'page' => $page,
            'manage' => $user->can('onboard-receivables.manage'), 'receive' => $user->hasRole('agency_manager') && $user->can('onboard-receivables.receive-cash'),
            'register' => $open ? $session->cashRegister?->label : null, 'agencyUuid' => $user->agency?->uuid,
            'canOpenCash' => $user->agency_id !== null && $user->can('cash.view'),
        ]);
    }
}
