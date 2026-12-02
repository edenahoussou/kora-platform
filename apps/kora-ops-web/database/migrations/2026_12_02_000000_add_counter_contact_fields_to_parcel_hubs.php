<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Public counter information for a deposit location: the label shown to
     * the sender, the address, the phone and the opening hours. Everything is
     * nullable so an existing hub keeps working until the operator fills it.
     */
    public function up(): void
    {
        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->string('counter_label', 120)->nullable()->after('kind');
            $table->string('address', 255)->nullable()->after('counter_label');
            $table->string('phone', 32)->nullable()->after('address');
            $table->string('hours_weekday', 120)->nullable()->after('phone');
            $table->string('hours_weekend', 120)->nullable()->after('hours_weekday');
        });
    }

    public function down(): void
    {
        Schema::table('parcel_hubs', function (Blueprint $table): void {
            $table->dropColumn(['counter_label', 'address', 'phone', 'hours_weekday', 'hours_weekend']);
        });
    }
};
