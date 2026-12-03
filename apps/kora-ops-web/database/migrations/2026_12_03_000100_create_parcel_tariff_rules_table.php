<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_tariff_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 32);
            $table->string('scope', 32)->nullable();
            $table->unsignedInteger('from_grams')->nullable();
            $table->unsignedInteger('to_grams')->nullable();
            $table->unsignedInteger('amount_fcfa')->nullable();
            $table->unsignedSmallInteger('basis_points')->nullable();
            $table->decimal('multiplier', 6, 3)->nullable();
            $table->boolean('active')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['kind', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_tariff_rules');
    }
};
