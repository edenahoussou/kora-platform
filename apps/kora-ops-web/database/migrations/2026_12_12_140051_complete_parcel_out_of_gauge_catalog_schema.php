<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('parcel_out_of_gauge_items')) {
            Schema::create('parcel_out_of_gauge_items', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('code', 32)->unique();
                $table->string('label', 120);
                $table->string('family', 40)->default('divers');
                $table->string('handling_label', 160)->nullable();
                $table->boolean('requires_registration_number')->default(false);
                $table->boolean('requires_fuel_drained')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('active')->default(true);
                $table->timestamp('archived_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('parcels', 'out_of_gauge_items')) {
            Schema::table('parcels', function (Blueprint $table): void {
                $table->json('out_of_gauge_items')->nullable();
            });
        }

        if (! Schema::hasColumn('parcel_tariff_rules', 'item_code')) {
            Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
                $table->string('item_code', 32)->nullable();
            });
        }

        Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
            $table->unique(['tariff_version_id', 'kind', 'item_code', 'scope'], 'parcel_tariff_item_zone_unique');
        });

        $items = [
            ['ENV', 'Enveloppe standard', 'documents'],
            ['VELO', 'Vélo', 'cycles'],
            ['MOTO-P', 'Moto ≤ 125 cm³', 'motos'],
            ['MOTO-G', 'Moto > 125 cm³', 'motos'],
            ['FRIGO-P', 'Réfrigérateur ou congélateur ≤ 150 L', 'électroménager'],
            ['FRIGO-G', 'Réfrigérateur ou congélateur > 150 L', 'électroménager'],
            ['TV-MEUBLE', 'Téléviseur ou meuble volumineux', 'mobilier'],
            ['SIEGE', 'Fauteuil ou chaise', 'mobilier'],
            ['MATELAS-P', 'Matelas 1 ou 2 places', 'mobilier'],
            ['MATELAS-G', 'Matelas 3 places', 'mobilier'],
            ['GROUPE', 'Petit groupe électrogène ou motopompe', 'équipement'],
            ['COUTURE', 'Machine à coudre', 'équipement'],
            ['CEREALES-P', 'Sac de céréales ≤ 50 kg', 'marchandises'],
            ['CEREALES-G', 'Sac de céréales > 50 et ≤ 100 kg', 'marchandises'],
            ['FRIPERIE-P', 'Ballot de vêtements ≤ 50 kg', 'marchandises'],
            ['FRIPERIE-G', 'Ballot de vêtements > 50 et ≤ 100 kg', 'marchandises'],
        ];

        foreach ($items as $index => [$code, $label, $family]) {
            DB::table('parcel_out_of_gauge_items')->insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'code' => $code,
                'label' => $label,
                'family' => $family,
                'sort_order' => ($index + 1) * 10,
                'requires_registration_number' => $family === 'motos',
                'requires_fuel_drained' => $family === 'motos' || $code === 'GROUPE',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Local databases may already have the catalogue and its columns from the preceding migration.
        Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
            $table->dropUnique('parcel_tariff_item_zone_unique');
        });
    }
};
