<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('group_booking_settings')
            ->whereNull('updated_by')
            ->where('minimum_passengers', 5)
            ->where('maximum_passengers', 10)
            ->update([
                'maximum_passengers' => 53,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('group_booking_settings')
            ->whereNull('updated_by')
            ->where('minimum_passengers', 5)
            ->where('maximum_passengers', 53)
            ->update([
                'maximum_passengers' => 10,
                'updated_at' => now(),
            ]);
    }
};
