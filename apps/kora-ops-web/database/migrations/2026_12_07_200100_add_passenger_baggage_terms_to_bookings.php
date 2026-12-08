<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['reservations', 'tickets'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedInteger('baggage_allowance_grams')->default(25000);
                $table->unsignedInteger('baggage_excess_per_kg_fcfa')->default(150);
            });
        }
    }

    public function down(): void
    {
        foreach (['tickets', 'reservations'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn(['baggage_allowance_grams', 'baggage_excess_per_kg_fcfa']);
            });
        }
    }
};
