<?php

namespace App\Modules\Dashboard\Data;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Year-end decoration periods of KORA OPS Web, in Benin local time.
 */
enum FestiveSeason: string
{
    case Christmas = 'christmas';
    case Holidays = 'holidays';
    case NewYear = 'new_year';

    public const TIMEZONE = 'Africa/Porto-Novo';

    public static function at(CarbonInterface $moment): ?self
    {
        $monthDay = (int) CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->format('nd');

        return match (true) {
            $monthDay >= 1224 && $monthDay <= 1226 => self::Christmas,
            $monthDay >= 1227 && $monthDay <= 1230 => self::Holidays,
            $monthDay === 1231, $monthDay <= 104 => self::NewYear,
            default => null,
        };
    }

    /**
     * Resolves the season to display: `auto` follows the calendar, a season
     * name forces it (previews), and anything else turns the theme off.
     *
     * @return array{key: string, year: int}|null
     */
    public static function current(): ?array
    {
        $mode = (string) config('kora.festive_theme');
        $season = $mode === 'auto' ? self::at(now()) : self::tryFrom($mode);

        if ($season === null) {
            return null;
        }

        $today = CarbonImmutable::now(self::TIMEZONE);

        return [
            'key' => $season->value,
            // From December onwards, the year being wished is the next one.
            'year' => $today->month === 12 ? $today->year + 1 : $today->year,
        ];
    }
}
