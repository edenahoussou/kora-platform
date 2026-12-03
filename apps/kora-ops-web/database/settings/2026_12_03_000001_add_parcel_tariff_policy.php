<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('parcel_tariff.engineEnabled', false);
        $this->migrator->add('parcel_tariff.outOfGaugeMode', 'undecided');
        $this->migrator->add('parcel_tariff.arbitrationNote', null);
    }
};
