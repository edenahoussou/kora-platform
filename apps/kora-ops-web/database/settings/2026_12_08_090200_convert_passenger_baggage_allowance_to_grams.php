<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->rename('operations.parcelPassengerBaggageAllowanceKg', 'operations.parcelPassengerBaggageAllowanceGrams');
        $this->migrator->update('operations.parcelPassengerBaggageAllowanceGrams', fn (int $kilograms): int => $kilograms * 1000);
    }
};
