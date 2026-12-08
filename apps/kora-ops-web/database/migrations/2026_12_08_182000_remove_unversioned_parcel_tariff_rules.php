<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('parcel_tariff_rules')->whereNull('tariff_version_id')->delete();

        Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
            $table->dropForeign(['tariff_version_id']);
            $table->foreignId('tariff_version_id')->nullable(false)->change();
            $table->foreign('tariff_version_id')->references('id')->on('parcel_tariff_versions')->restrictOnDelete();
        });
    }
};
