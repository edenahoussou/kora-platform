<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Double confirmation des remises d'espèces (MEZ-197, retour lead).
 *
 * « Une fois que l'agence encaisse, il faut que les deux puissent confirmer
 * qu'il a vraiment reçu en espèces tel montant. » Une remise n'est donc plus
 * validée d'office par le seul enregistrement : elle est *déclarée* par
 * l'agence, puis confirmée par chacune des deux parties. Tant que les deux
 * confirmations ne sont pas là, elle ne solde aucune créance.
 *
 * Migration additive : deux horodatages et deux auteurs par remise, plus la
 * conversion des lignes historiques (`validated` → `confirmed`, chacune
 * confirmée des deux côtés par construction, puisque c'était l'ancien
 * comportement).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboard_remittances', function (Blueprint $table): void {
            $table->timestamp('declared_at')->nullable()->after('status');
            $table->foreignId('declared_by')->nullable()->after('declared_at')->constrained('users')->nullOnDelete();
            $table->timestamp('conductor_confirmed_at')->nullable()->after('declared_by');
            $table->foreignId('conductor_confirmed_by')->nullable()->after('conductor_confirmed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('receiver_confirmed_at')->nullable()->after('conductor_confirmed_by');
            $table->foreignId('receiver_confirmed_by')->nullable()->after('receiver_confirmed_at')->constrained('users')->nullOnDelete();
            $table->string('rejection_reason', 255)->nullable()->after('receiver_confirmed_by');
        });

        DB::table('onboard_remittances')
            ->where('status', 'validated')
            ->update([
                'status' => 'confirmed',
                'declared_at' => DB::raw('created_at'),
                'conductor_confirmed_at' => DB::raw('created_at'),
                'conductor_confirmed_by' => DB::raw('conductor_user_id'),
                'receiver_confirmed_at' => DB::raw('created_at'),
                'receiver_confirmed_by' => DB::raw('received_by'),
            ]);
    }

    public function down(): void
    {
        DB::table('onboard_remittances')
            ->where('status', 'confirmed')
            ->update(['status' => 'validated']);

        Schema::table('onboard_remittances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('declared_by');
            $table->dropConstrainedForeignId('conductor_confirmed_by');
            $table->dropConstrainedForeignId('receiver_confirmed_by');
            $table->dropColumn([
                'declared_at',
                'conductor_confirmed_at',
                'receiver_confirmed_at',
                'rejection_reason',
            ]);
        });
    }
};
