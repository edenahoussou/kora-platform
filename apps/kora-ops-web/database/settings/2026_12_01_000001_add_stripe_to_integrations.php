<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $stripe = config('payments.providers.stripe', []);

        $this->migrator->add('integrations.stripeEnabled', (bool) ($stripe['enabled'] ?? false));
        $this->migrator->add('integrations.stripePublishableKey', $stripe['publishable_key'] ?? null);
        $this->migrator->addEncrypted('integrations.stripeSecretKey', $stripe['secret_key'] ?? null);
        $this->migrator->addEncrypted('integrations.stripeWebhookSecret', $stripe['webhook_secret'] ?? null);
        $this->migrator->add('integrations.stripeEnvironment', (string) ($stripe['environment'] ?? 'test'));
        $this->migrator->add('integrations.stripeSuccessUrl', $stripe['success_url'] ?? null);
        $this->migrator->add('integrations.stripeCancelUrl', $stripe['cancel_url'] ?? null);
    }
};
