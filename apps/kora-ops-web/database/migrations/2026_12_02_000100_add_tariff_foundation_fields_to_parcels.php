<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Captures what the tariff grid needs to know about a parcel without changing
 * a single amount: declared value, goods category, distance band and the
 * out-of-gauge (per-piece) flag. Rates stay in the code that owns them and are
 * wired only once the lead has arbitrated them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table): void {
            $table->unsignedBigInteger('declared_value')->nullable()->after('declared_grams');
            $table->string('goods_category', 32)->nullable()->after('declared_value');
            $table->string('pricing_zone', 1)->nullable()->after('goods_category');
            $table->boolean('is_out_of_gauge')->default(false)->after('pricing_zone');
            $table->string('out_of_gauge_item', 80)->nullable()->after('is_out_of_gauge');
        });
    }

    public function down(): void
    {
        Schema::table('parcels', function (Blueprint $table): void {
            $table->dropColumn([
                'declared_value',
                'goods_category',
                'pricing_zone',
                'is_out_of_gauge',
                'out_of_gauge_item',
            ]);
        });
    }
};
