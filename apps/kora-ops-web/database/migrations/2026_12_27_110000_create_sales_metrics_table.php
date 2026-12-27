<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_metrics', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->char('project', 64);
            $table->char('journey', 64);
            $table->string('event', 48);
            $table->json('properties');
            $table->timestamp('occurred_at');
            $table->timestamp('available_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->index(['project', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_metrics');
    }
};
