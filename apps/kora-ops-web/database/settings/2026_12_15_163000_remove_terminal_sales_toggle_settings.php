<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->deleteIfExists('operations.onboardSalesEnabled');
        $this->migrator->deleteIfExists('operations.terminalCounterEnabled');
    }
};
