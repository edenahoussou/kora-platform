<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('operations.parcelCapacityPersonWeightGrams', 80_000);
        $this->migrator->add('operations.parcelCapacitySafetyMarginGrams', 200_000);
    }
};
