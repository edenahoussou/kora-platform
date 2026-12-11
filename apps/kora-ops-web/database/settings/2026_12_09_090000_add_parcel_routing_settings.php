<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('operations.parcelRoutingMaxLegs', 3);
        $this->migrator->add('operations.parcelRoutingConnectionMarginMinutes', 45);
        $this->migrator->add('operations.parcelRoutingMaxWaitHours', 12);
    }
};
