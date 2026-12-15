<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['onboard_receivables', 'onboard_remittances'] as $table) {
            if (DB::table($table)->where('holder_type', '!=', 'user')->exists()) {
                throw new RuntimeException("Créances ou remises collectives dans $table. Régularisation préalable requise.");
            }
        }
        foreach (['reservations', 'payments'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->string('sale_support', 20)->default('unknown')->index();
                $table->foreignId('sale_terminal_id')->nullable()->constrained('terminals_p501')->nullOnDelete();
                if ($name === 'payments') {
                    $table->json('seller_snapshot')->nullable();
                }
            });
        }
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->foreignId('onboard_remittance_id')->nullable()->unique()->constrained('onboard_remittances')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->dropUnique(['onboard_remittance_id']);
            $table->dropConstrainedForeignId('onboard_remittance_id');
        });
        foreach (['reservations', 'payments'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex(['sale_support']);
                $table->dropConstrainedForeignId('sale_terminal_id');
                $table->dropColumn('sale_support');
                if ($name === 'payments') {
                    $table->dropColumn('seller_snapshot');
                }
            });
        }
    }
};
