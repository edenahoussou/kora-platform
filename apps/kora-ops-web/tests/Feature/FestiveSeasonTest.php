<?php

use App\Modules\Dashboard\Data\FestiveSeason;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

it('follows the year-end calendar in Benin local time', function (string $moment, ?FestiveSeason $expected): void {
    expect(FestiveSeason::at(CarbonImmutable::parse($moment, FestiveSeason::TIMEZONE)->utc()))->toBe($expected);
})->with([
    'eve of the season' => ['2026-12-23 23:59:59', null],
    'christmas opens' => ['2026-12-24 00:00:00', FestiveSeason::Christmas],
    'christmas closes' => ['2026-12-26 23:59:59', FestiveSeason::Christmas],
    'holidays open' => ['2026-12-27 00:00:00', FestiveSeason::Holidays],
    'holidays close' => ['2026-12-30 23:59:59', FestiveSeason::Holidays],
    'new year opens' => ['2026-12-31 00:00:00', FestiveSeason::NewYear],
    'new year closes' => ['2027-01-04 23:59:59', FestiveSeason::NewYear],
    'back to normal' => ['2027-01-05 00:00:00', null],
    'ordinary day' => ['2027-07-14 12:00:00', null],
]);

it('shares the season and the wished year on the login page', function (string $moment): void {
    config(['kora.festive_theme' => 'auto']);
    $this->travelTo(CarbonImmutable::parse($moment, FestiveSeason::TIMEZONE));

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('festiveSeason', ['key' => 'new_year', 'year' => 2027]));
})->with(['2026-12-31 10:00:00', '2027-01-02 10:00:00']);

it('can be turned off or forced from the configuration', function (string $mode, ?string $expected): void {
    config(['kora.festive_theme' => $mode]);
    $this->travelTo(CarbonImmutable::parse('2026-12-25 10:00:00', FestiveSeason::TIMEZONE));

    expect(FestiveSeason::current()['key'] ?? null)->toBe($expected);
})->with([
    ['off', null],
    ['holidays', 'holidays'],
]);
