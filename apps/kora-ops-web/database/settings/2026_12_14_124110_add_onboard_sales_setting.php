<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('operations.onboardSalesEnabled', (bool) config('kora.departures.onboard_sales_enabled', false));
    }
};
