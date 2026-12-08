<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('operations.parcelPassengerBaggageAllowanceKg', 25);
        $this->migrator->add('operations.parcelPassengerBaggageExcessPerKgFcfa', 150);
    }
};
