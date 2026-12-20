<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->string('external_provider', 64)->nullable();
            $table->string('external_reference', 128)->nullable();
            $table->unique(['external_provider', 'external_reference'], 'refund_provider_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropUnique('refund_provider_reference_unique');
            $table->dropColumn(['external_provider', 'external_reference']);
        });
    }
};
