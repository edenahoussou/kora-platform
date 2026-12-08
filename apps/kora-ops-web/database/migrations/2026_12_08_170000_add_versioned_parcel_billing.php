<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcel_tariff_versions', function (Blueprint $table): void {
            $table->unsignedInteger('return_amount_fcfa')->nullable();
        });
        Schema::table('parcels', function (Blueprint $table): void {
            $table->foreignId('destination_hub_id')->nullable()->constrained('parcel_hubs')->restrictOnDelete();
        });
        Schema::table('parcel_charges', function (Blueprint $table): void {
            $table->foreignId('tariff_version_id')->nullable()->constrained('parcel_tariff_versions')->restrictOnDelete();
            $table->json('pricing_snapshot')->nullable();
        });
    }
};
