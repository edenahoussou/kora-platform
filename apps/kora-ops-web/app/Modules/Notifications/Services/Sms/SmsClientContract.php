<?php

namespace App\Modules\Notifications\Services\Sms;

interface SmsClientContract
{
    public function isConfigured(): bool;

    /**
     * @return array{message_id: string|null, credits_used: float|null, duplicate: bool}
     */
    public function send(string $recipient, string $content, ?string $externalId = null): array;
}
