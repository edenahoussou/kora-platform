<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Traçabilité financière de la vente convoyeur (MEZ-197).
 *
 * - onboard_receivables : une créance par vente encaissée par le convoyeur
 *   (espèces à reverser = cash_due, ou MoMo déclaré à vérifier = momo_declared).
 * - onboard_remittances : une remise d'espèces du convoyeur à un responsable
 *   (partielle ou globale).
 * - onboard_remittance_allocations : affectation d'une remise aux créances
 *   (FIFO), qui permet les reversements multiples et les remises globales.
 *
 * Le statut du billet/paiement est volontairement INDÉPENDANT du statut de
 * reversement : un passager peut voyager avec un billet valide alors que le
 * convoyeur n'a pas encore reversé les espèces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboard_receivables', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('payment_id')->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('conductor_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('agency_id')->nullable()->constrained('agencies')->nullOnDelete();
            $table->foreignId('departure_id')->constrained('departures')->restrictOnDelete();
            $table->string('kind', 20); // cash_due | momo_declared
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            // MoMo déclaré : pending -> verified | rejected. NULL pour les espèces.
            $table->string('verification_status', 20)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('verification_note', 500)->nullable();
            // Reversement espèces : pending -> partially_remitted -> settled (dérivé des allocations validées).
            $table->string('status', 30)->default('pending');
            $table->timestamps();

            $table->index(['conductor_user_id', 'status']);
            $table->index(['agency_id', 'status']);
            $table->index(['departure_id']);
        });

        Schema::create('onboard_remittances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('conductor_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->string('reference', 100)->nullable();
            $table->string('status', 20); // validated (reception = validation au MVP) | rejected
            $table->timestamps();

            $table->index(['conductor_user_id', 'created_at']);
        });

        Schema::create('onboard_remittance_allocations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('remittance_id')->constrained('onboard_remittances')->cascadeOnDelete();
            $table->foreignId('receivable_id')->constrained('onboard_receivables')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamps();

            $table->index(['receivable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboard_remittance_allocations');
        Schema::dropIfExists('onboard_remittances');
        Schema::dropIfExists('onboard_receivables');
    }
};
