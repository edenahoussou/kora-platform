<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vente convoyeur ouverte aux rôles d'agence (MEZ-197, retour lead).
 *
 * Une vente encaissée par un agent ou un chef d'agence n'est pas une
 * créance personnelle : l'espèces est dans la caisse de l'agence, pas dans
 * la poche d'un individu. Ces deux tables gagnent donc un `holder_type`
 * explicite (personne | agence) plutôt qu'une réinterprétation de
 * `conductor_user_id`, qui garde son sens : la personne qui a encaissé (et,
 * pour une remise, celle qui la déclare).
 *
 * Migration purement additive : aucune colonne existante n'est modifiée,
 * donc aucun historique à réinterpréter — les lignes antérieures restent
 * `holder_type = user`, comportement inchangé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboard_receivables', function (Blueprint $table): void {
            $table->string('holder_type', 20)->default('user')->after('kind');
            $table->index(['holder_type', 'agency_id', 'status'], 'onboard_receivables_holder_index');
        });

        Schema::table('onboard_remittances', function (Blueprint $table): void {
            $table->string('holder_type', 20)->default('user')->after('conductor_user_id');
            $table->foreignId('agency_id')->nullable()->after('holder_type')->constrained('agencies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('onboard_receivables', function (Blueprint $table): void {
            $table->dropIndex('onboard_receivables_holder_index');
            $table->dropColumn('holder_type');
        });

        Schema::table('onboard_remittances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('agency_id');
            $table->dropColumn('holder_type');
        });
    }
};
