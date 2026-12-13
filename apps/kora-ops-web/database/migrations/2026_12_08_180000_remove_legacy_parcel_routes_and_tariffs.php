<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('parcel_charges', 'tariff_id')) {
            Schema::table('parcel_charges', fn (Blueprint $table) => $table->dropConstrainedForeignId('tariff_id'));
        }

        if (Schema::hasColumn('parcels', 'corridor_id')) {
            Schema::table('parcels', fn (Blueprint $table) => $table->dropConstrainedForeignId('corridor_id'));
        }

        Schema::dropIfExists('parcel_tariffs');
        Schema::dropIfExists('parcel_corridors');

        Schema::table('parcels', function (Blueprint $table): void {
            $table->unsignedBigInteger('deposit_hub_id')->nullable(false)->change();
            $table->foreignId('destination_hub_id')->nullable(false)->change();
        });
    }
};
