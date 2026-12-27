<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Modules\Monitoring\Services\SalesAnalytics;
use Illuminate\Http\JsonResponse;

final class PassengerAnalyticsConfigurationController
{
    /**
     * Configuration PostHog de l'application passager
     *
     * @group Passager
     *
     * @unauthenticated
     *
     * Android et iOS utilisent le projet du serveur. En cas d'erreur ou d'environnement différent, désactiver la collecte.
     *
     * @response 200 scenario="Collecte disponible" {"data":{"enabled":true,"project_api_key":"phc_example","host":"https://eu.i.posthog.com","environment_name":"staging","session_replay_enabled":false,"session_replay_sample_rate":null}}
     * @response 200 scenario="Collecte désactivée" {"data":{"enabled":false}}
     * @response 429 scenario="Limite de débit dépassée" {"message":"Too Many Requests"}
     */
    public function show(SalesAnalytics $analytics): JsonResponse
    {
        $key = config('analytics.key');
        $enabled = config('analytics.passenger_enabled') === true && is_string($key)
            && preg_match('/\Aphc_[A-Za-z0-9_-]+\z/', $key) === 1 && $analytics->project() !== null;

        return response()->json(['data' => $enabled ? [
            'enabled' => true,
            'project_api_key' => $key,
            'host' => 'https://'.config('analytics.region').'.i.posthog.com',
            'environment_name' => config('analytics.environment'),
            'session_replay_enabled' => false,
            'session_replay_sample_rate' => null,
        ] : ['enabled' => false]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
