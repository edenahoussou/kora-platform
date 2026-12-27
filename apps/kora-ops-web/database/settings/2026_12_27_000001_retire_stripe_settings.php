<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        foreach (['Enabled', 'PublishableKey', 'SecretKey', 'WebhookSecret', 'Environment', 'SuccessUrl', 'CancelUrl'] as $suffix) {
            $key = 'integrations.stripe'.$suffix;
            if ($this->migrator->exists($key)) {
                $this->migrator->delete($key);
            }
        }
    }
};
