<?php

beforeEach(function () {
    config(['analytics.enabled' => true, 'analytics.passenger_enabled' => true, 'analytics.environment' => 'staging', 'analytics.project' => 'staging', 'analytics.region' => 'eu', 'analytics.key' => 'phc_testPublicProject']);
});

it('serves only public passenger analytics settings before login', function (string $env, string $region) {
    config(['analytics.environment' => $env, 'analytics.project' => $env, 'analytics.region' => $region]);
    $this->getJson('/api/v1/passenger/analytics-configuration?platform=ios&environment=other')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
            'enabled' => true, 'project_api_key' => 'phc_testPublicProject', 'host' => "https://$region.i.posthog.com",
            'environment_name' => $env, 'session_replay_enabled' => false, 'session_replay_sample_rate' => null,
        ]]);
})->with([['staging', 'eu'], ['production', 'us']]);

it('withholds analytics credentials when disabled or unsafe', function (string $field, mixed $value) {
    config(["analytics.$field" => $value]);
    $this->getJson('/api/v1/passenger/analytics-configuration')->assertOk()->assertExactJson(['data' => ['enabled' => false]]);
})->with([['enabled', false], ['passenger_enabled', false], ['project', 'production'], ['environment', 'local'], ['region', 'other'], ['key', null], ['key', 'phx_private'], ['key', 'phc_public extra']]);

it('limits public configuration requests by IP independently of Firebase', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50']);
    for ($i = 0; $i < 45; $i++) {
        $this->getJson('/api/v1/passenger/analytics-configuration')->assertOk();
    }
    $this->getJson('/api/v1/passenger/analytics-configuration')->assertStatus(429);
    $this->getJson('/api/v1/passenger/firebase-configuration?platform=ios')->assertOk();
});
