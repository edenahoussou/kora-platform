<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('lines')->whereNotNull('one_off_route_key')->whereNull('countries_crossed')
            ->select('id')->chunkById(200, function (Collection $lines): void {
                $stops = DB::table('stops')->whereIn('line_id', $lines->pluck('id'))
                    ->orderBy('stop_order')->get(['line_id', 'country'])->groupBy('line_id');

                foreach ($stops as $lineId => $lineStops) {
                    $countries = $lineStops->pluck('country')->filter()->unique()->values()->all();

                    DB::table('lines')->where('id', $lineId)->whereNull('countries_crossed')
                        ->update(['countries_crossed' => json_encode($countries, JSON_THROW_ON_ERROR)]);
                }
            });
    }

    public function down(): void
    {
        // Les pays complétés restent des données valides lors d'un retour de version.
    }
};
