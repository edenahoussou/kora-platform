<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcel_soute_budgets', function (Blueprint $table): void {
            $table->unsignedInteger('authorized_weight_grams')->nullable();
            $table->unsignedInteger('empty_weight_grams')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('parcel_soute_budgets', function (Blueprint $table): void {
            $table->dropColumn(['authorized_weight_grams', 'empty_weight_grams']);
        });
    }
};
