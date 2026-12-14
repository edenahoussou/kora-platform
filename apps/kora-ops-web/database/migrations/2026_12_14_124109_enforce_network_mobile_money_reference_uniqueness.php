<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Les références PSP identifient des checkouts et non des dépôts déclarés.
        $duplicates = DB::table('payments')->select('mobile_money_network', 'provider_reference')->whereColumn('provider', 'mobile_money_network')
            ->whereNotNull('provider_reference')->groupBy('mobile_money_network', 'provider_reference')
            ->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Doublons MoMo à rapprocher par opérateur et référence avant migration.');
        }
        DB::statement('CREATE UNIQUE INDEX payments_manual_momo_network_reference ON payments (mobile_money_network, provider_reference) WHERE provider = mobile_money_network AND provider_reference IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_manual_momo_network_reference');
    }
};
