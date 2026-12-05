<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lines', function (Blueprint $table): void {
            $table->string('one_off_route_key', 64)->nullable()->unique();
        });

        Schema::create('one_off_departures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->date('service_date')->index();
            $table->foreignId('departure_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->json('payload');
            $table->timestamps();
        });

        Schema::table('fares', function (Blueprint $table): void {
            $table->foreignId('departure_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique(['departure_id', 'origin_stop_id', 'destination_stop_id'], 'fares_one_off_segment_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('one_off_departures')->exists()) {
            throw new RuntimeException('La migration ne peut plus être annulée après la création de départs ponctuels.');
        }

        Schema::table('fares', function (Blueprint $table): void {
            $table->dropUnique('fares_one_off_segment_unique');
            $table->dropConstrainedForeignId('departure_id');
        });

        Schema::dropIfExists('one_off_departures');

        Schema::table('lines', function (Blueprint $table): void {
            $table->dropUnique(['one_off_route_key']);
            $table->dropColumn('one_off_route_key');
        });
    }
};
