<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_itineraries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('parcel_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->string('status', 24)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['parcel_id', 'revision']);
        });

        Schema::create('parcel_itinerary_legs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('itinerary_id')->constrained('parcel_itineraries')->restrictOnDelete();
            $table->unsignedSmallInteger('leg_order');
            $table->foreignId('departure_id')->constrained()->restrictOnDelete();
            $table->foreignId('origin_stop_id')->constrained('stops')->restrictOnDelete();
            $table->foreignId('destination_stop_id')->constrained('stops')->restrictOnDelete();
            $table->timestampTz('planned_departure_at');
            $table->timestampTz('planned_arrival_at')->nullable();
            $table->unsignedInteger('capacity_grams')->nullable();
            $table->unsignedInteger('reserved_grams')->default(0);
            $table->unsignedInteger('available_grams')->nullable();
            $table->string('capacity_status', 24)->index();
            $table->timestampsTz();
            $table->unique(['itinerary_id', 'leg_order']);
        });

        Schema::table('parcel_assignments', function (Blueprint $table): void {
            $table->foreignId('itinerary_leg_id')->nullable()->after('parcel_id')
                ->constrained('parcel_itinerary_legs')->restrictOnDelete();
            $table->foreignId('origin_stop_id')->nullable()->after('bus_id')
                ->constrained('stops')->restrictOnDelete();
            $table->foreignId('destination_stop_id')->nullable()->after('origin_stop_id')
                ->constrained('stops')->restrictOnDelete();
        });

        Schema::table('parcels', function (Blueprint $table): void {
            $table->foreignId('custody_physical_stop_id')->nullable()->after('custody_hub_id')
                ->constrained('physical_stops')->restrictOnDelete();
        });

        Schema::table('parcel_events', function (Blueprint $table): void {
            $table->foreignId('physical_stop_id')->nullable()->after('hub_id')
                ->constrained('physical_stops')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('parcel_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('physical_stop_id');
        });

        Schema::table('parcels', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('custody_physical_stop_id');
        });

        Schema::table('parcel_assignments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('destination_stop_id');
            $table->dropConstrainedForeignId('origin_stop_id');
            $table->dropConstrainedForeignId('itinerary_leg_id');
        });

        Schema::dropIfExists('parcel_itinerary_legs');
        Schema::dropIfExists('parcel_itineraries');
    }
};
