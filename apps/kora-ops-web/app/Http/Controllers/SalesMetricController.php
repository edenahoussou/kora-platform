<?php

namespace App\Http\Controllers;

use App\Modules\Monitoring\Services\SalesAnalytics;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;

final class SalesMetricController
{
    public function __invoke(Request $request, SalesAnalytics $analytics): Response
    {
        abort_unless($analytics->project() !== null, 404);
        $data = $request->validate([
            'context' => 'required|string|max:2048',
            'id' => 'required|uuid', 'journey' => 'sometimes|uuid',
            'event' => 'required|in:search_performed,payment_method_offered,payment_method_selected,sale_error',
            'method' => 'required_if:event,payment_method_offered,payment_method_selected|in:cash,wallet,mobile_money,company_credit',
            'results' => 'required_if:event,search_performed|integer|min:0|max:1000',
            'reason' => 'required_if:event,sale_error|in:validation,network,unavailable',
        ]);
        try {
            $context = json_decode(Crypt::decryptString($data['context']), true);
        } catch (DecryptException) {
            abort(403);
        }
        $user = $request->user();
        abort_unless(is_array($context) && ($context['project'] ?? null) === $analytics->project()
            && $context['user'] === $user->getKey() && $context['until'] > now()->timestamp, 403);
        $fields = ['browser' => $data['journey'] ?? $context['journey'], 'channel' => $context['channel'], 'agency' => $user->agency_id, 'role' => $user->getRoleNames()->sort()->first()];
        $fields += match ($data['event']) {
            'search_performed' => ['results' => (int) $data['results']],
            'sale_error' => ['reason' => $data['reason']],
            default => ['method' => $data['method']],
        };
        $analytics->record($data['event'], $context['product'], $context['journey'], $data['id'], $fields);

        return response()->noContent();
    }
}
