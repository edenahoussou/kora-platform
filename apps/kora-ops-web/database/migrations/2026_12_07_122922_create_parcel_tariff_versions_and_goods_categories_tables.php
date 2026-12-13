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
        Schema::create('parcel_goods_categories', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 32)->unique();
            $table->string('label', 100);
            $table->boolean('active')->default(true)->index();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('parcel_tariff_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('version_number')->unique();
            $table->string('status', 16)->default('draft')->index();
            $table->unsignedInteger('high_value_threshold_fcfa')->default(300000);
            $table->timestamp('effective_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('copied_from_version_id')->nullable()->constrained('parcel_tariff_versions')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'effective_at']);
        });

        Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
            $table->foreignId('tariff_version_id')->nullable()->after('uuid')->constrained('parcel_tariff_versions')->nullOnDelete();
            $table->unsignedInteger('from_value_fcfa')->nullable()->after('to_grams');
            $table->unsignedInteger('to_value_fcfa')->nullable()->after('from_value_fcfa');
            $table->unsignedSmallInteger('minimum_basis_points')->nullable()->after('basis_points');
            $table->unsignedSmallInteger('maximum_basis_points')->nullable()->after('minimum_basis_points');
            $table->index(['tariff_version_id', 'kind', 'scope']);
        });

        $now = now();
        foreach ([
            ['staple_food', 'Denrées alimentaires et biens de première nécessité'],
            ['personal_goods', 'Effets personnels et biens courants'],
            ['electronics_valuables', 'Électronique, biens de valeur et pièces détachées'],
        ] as [$code, $label]) {
            DB::table('parcel_goods_categories')->insert([
                'uuid' => (string) Str::uuid(),
                'code' => $code,
                'label' => $label,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('parcel_tariff_rules', function (Blueprint $table): void {
            $table->dropIndex(['tariff_version_id', 'kind', 'scope']);
            $table->dropConstrainedForeignId('tariff_version_id');
            $table->dropColumn(['from_value_fcfa', 'to_value_fcfa', 'minimum_basis_points', 'maximum_basis_points']);
        });

        Schema::dropIfExists('parcel_tariff_versions');
        Schema::dropIfExists('parcel_goods_categories');
    }
};
