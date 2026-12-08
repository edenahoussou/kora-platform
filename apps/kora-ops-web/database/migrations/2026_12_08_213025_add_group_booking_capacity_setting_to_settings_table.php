<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $maximumPassengers = (int) (DB::table('group_booking_settings')->value('maximum_passengers') ?? 53);

        DB::table('settings')->insertOrIgnore([
            'group' => 'operations',
            'name' => 'groupBookingMaximumPassengers',
            'locked' => false,
            'payload' => json_encode($maximumPassengers, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('group', 'operations')
            ->where('name', 'groupBookingMaximumPassengers')
            ->delete();
    }
};
