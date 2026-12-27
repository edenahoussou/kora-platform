<?php

return [
    'passenger_enabled' => env('POSTHOG_PASSENGER_ENABLED', false),
    'enabled' => env('POSTHOG_ENABLED', false),
    'environment' => env('APP_ENV'),
    'project' => env('POSTHOG_PROJECT_ENV'),
    'key' => env('POSTHOG_PROJECT_KEY'),
    'region' => env('POSTHOG_REGION'),
];
