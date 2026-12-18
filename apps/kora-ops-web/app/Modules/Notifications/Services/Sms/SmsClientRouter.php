<?php

namespace App\Modules\Notifications\Services\Sms;

use App\Modules\Settings\Settings\IntegrationsSettings;

final class SmsClientRouter implements SmsClientContract
{
    public function __construct(
        private readonly ConexteoSmsClient $conexteo,
        private readonly MoovAfricaSmsClient $moov,
        private readonly IntegrationsSettings $settings,
    ) {}

    public function isConfigured(): bool
    {
        return $this->activeClient()->isConfigured();
    }

    /**
     * @return array{message_id: string|null, credits_used: float|null, duplicate: bool}
     */
    public function send(string $recipient, string $content, ?string $externalId = null): array
    {
        return $this->activeClient()->send($recipient, $content, $externalId);
    }

    private function activeClient(): SmsClientContract
    {
        return $this->settings->moovEnabled ? $this->moov : $this->conexteo;
    }
}
