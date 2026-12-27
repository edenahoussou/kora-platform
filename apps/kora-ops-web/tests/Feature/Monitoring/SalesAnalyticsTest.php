<?php

use App\Models\User;
use App\Modules\Monitoring\Services\SalesAnalytics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['analytics.project' => 'staging', 'analytics.key' => 'local-test', 'analytics.region' => 'eu']);
});

it('does not collect by default or on an environment mismatch', function (): void {
    $analytics = app(SalesAnalytics::class);
    $analytics->record('bus_booking_paid', 'bus', 12, 12);
    config(['analytics.enabled' => true, 'analytics.project' => 'production']);
    $analytics->record('bus_booking_paid', 'bus', 12, 12);
    expect(DB::table('sales_metrics')->count())->toBe(0);
    Http::assertNothingSent();
});

it('discards rolled back sales and deduplicates committed milestones without leaking payloads', function (): void {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging']);
    $analytics = app(SalesAnalytics::class);
    DB::beginTransaction();
    $analytics->record('bus_booking_paid', 'bus', 42, 42);
    DB::rollBack();
    expect(DB::table('sales_metrics')->count())->toBe(0);
    foreach ([1, 2] as $attempt) {
        DB::transaction(fn () => $analytics->record('bus_booking_paid', 'bus', 42, 42, ['phone' => 'private', 'provider' => 'private']));
    }
    $analytics->record('bus_ticket_issued', 'bus', 42, 43);
    $analytics->record('unknown', 'bus', 42, 44);
    $rows = DB::table('sales_metrics')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('journey')->unique())->toHaveCount(1)
        ->and($rows->toJson())->not->toContain('private', 'local-test');
    Http::assertNothingSent();
});

it('retries transient failures with stable identifiers and never forwards events to another project', function (): void {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging']);
    Http::fake(['https://eu.i.posthog.com/batch/' => Http::sequence()->pushStatus(503)->push(['status' => 1])]);
    app(SalesAnalytics::class)->record('parcel_paid', 'parcel', 51, 51);
    $this->artisan('analytics:send')->assertFailed();
    $this->artisan('analytics:send')->assertSuccessful();
    Http::assertSentCount(1);
    $this->travel(2)->minutes();
    config(['analytics.key' => 'another-project']);
    $this->artisan('analytics:send')->assertSuccessful();
    Http::assertSentCount(1);
    config(['analytics.key' => 'local-test']);
    $this->artisan('analytics:send')->assertSuccessful();
    $this->artisan('analytics:send')->assertSuccessful();
    Http::assertSentCount(2);
    $events = Http::recorded()->map(fn ($pair) => $pair[0]['batch'][0]);
    expect($events[0])->toBe($events[1])
        ->and($events[0]['event'])->toBe('parcel_paid')
        ->and($events[0]['properties']['$process_person_profile'])->toBeFalse()
        ->and($events[0]['properties']['distinct_id'])->not->toBe('51');
});

it('accepts empty searches only for the authenticated sale context and rejects fabricated sales', function () {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging']);
    $user = User::factory()->create();
    $this->actingAs($user);
    $context = app(SalesAnalytics::class)->context($user, 'kora-point.sale');
    $payload = ['context' => $context, 'event' => 'search_performed', 'results' => 0, 'id' => fake()->uuid()];
    $this->postJson('/sales-metrics', $payload)->assertNoContent();
    $this->postJson('/sales-metrics', $payload)->assertNoContent();
    $this->postJson('/sales-metrics', ['event' => 'bus_booking_paid'] + $payload)->assertUnprocessable();
    $this->actingAs(User::factory()->create())->postJson('/sales-metrics', $payload)->assertForbidden();
    $this->actingAs($user);
    $this->travel(3)->hours();
    $this->postJson('/sales-metrics', $payload)->assertForbidden();
    expect(DB::table('sales_metrics')->count())->toBe(1)
        ->and(json_decode(DB::table('sales_metrics')->value('properties'), true))->toMatchArray(['channel' => 'kora_point', 'results' => 0]);
});

it('does not acknowledge an unsuccessful response with a successful HTTP status', function () {
    config(['analytics.enabled' => true, 'analytics.environment' => 'staging']);
    Http::fake(['*' => Http::response(['status' => 0], 200)]);
    app(SalesAnalytics::class)->record('parcel_paid', 'parcel', 1, 1);
    $this->artisan('analytics:send')->assertFailed();
    expect(DB::table('sales_metrics')->whereNull('sent_at')->count())->toBe(1);
});
