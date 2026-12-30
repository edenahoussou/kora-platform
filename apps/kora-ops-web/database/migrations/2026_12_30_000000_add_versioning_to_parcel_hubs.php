<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moving a deposit location to another stop keeps the previous row for the
 * parcels that already reference it, so uniqueness only applies to current rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->timestampTz('replaced_at')->nullable();
            $table->foreignId('replaced_by_id')->nullable()->index()->constrained('parcel_hubs')->restrictOnDelete();
        });

        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->dropUnique(['agency_id', 'stop_id']);
            $table->dropUnique(['kora_point_id']);
        });

        DB::statement('CREATE UNIQUE INDEX parcel_hubs_current_agency_stop_unique ON parcel_hubs (agency_id, stop_id) WHERE replaced_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX parcel_hubs_current_kora_point_unique ON parcel_hubs (kora_point_id) WHERE replaced_at IS NULL');
    }

    /** Fails on purpose once a location has several versions: history is never dropped. */
    public function down(): void
    {
        DB::statement('DROP INDEX parcel_hubs_current_agency_stop_unique');
        DB::statement('DROP INDEX parcel_hubs_current_kora_point_unique');

        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->unique(['agency_id', 'stop_id']);
            $table->unique('kora_point_id');
        });

        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('replaced_by_id');
            $table->dropColumn('replaced_at');
        });
    }
};
