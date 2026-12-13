<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('parcel_tariff.engineEnabled');
        $this->migrator->deleteIfExists('parcel_tariff.outOfGaugeMode');
        $this->migrator->deleteIfExists('parcel_tariff.arbitrationNote');
    }
};
