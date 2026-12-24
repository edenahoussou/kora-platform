<?php

namespace App\Modules\Notifications\Services\Sms;

use App\Modules\Settings\Settings\IntegrationsSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MoovAfricaSmsClient implements SmsClientContract
{
    public function __construct(private readonly IntegrationsSettings $settings) {}

    public function isConfigured(): bool
    {
        return (bool) $this->settings->moovEnabled
            && filled($this->settings->moovUsername)
            && filled($this->settings->moovPassword)
            && filled($this->settings->moovApiKey)
            && filled($this->settings->moovSenderId);
    }

    /**
     * @return array{message_id: string|null, credits_used: float|null, duplicate: bool}
     */
    public function send(string $recipient, string $content, ?string $externalId = null): array
    {
        $refnumber = $externalId ?? (string) Str::uuid();

        $xml = $this->get($recipient, $content, $refnumber);

        $errorCode = (int) ($xml->ErrorCode ?? -1);

        if ($errorCode !== 0) {
            throw MoovAfricaSmsException::fromErrorCode(
                $errorCode,
                (string) ($xml->ErrorMessage ?? 'erreur inconnue'),
            );
        }

        return [
            'message_id' => isset($xml->ReferenceNumber) ? (string) $xml->ReferenceNumber : null,
            'credits_used' => null,
            'duplicate' => false,
        ];
    }

    /**
     * Moov attend le numéro sans « + », au format béninois à dix chiffres : 22901XXXXXXXX.
     */
    private function formatRecipient(string $recipient): string
    {
        $digits = (string) preg_replace('/\D+/', '', $recipient);

        return (string) preg_replace('/^229(\d{8})$/', '22901$1', $digits);
    }

    private function get(string $recipient, string $content, string $refnumber): \SimpleXMLElement
    {
        try {
            $response = Http::withOptions(['verify' => false]) // cert auto-signé Moov (CN=10.18.30.2)
                ->timeout(15)
                ->connectTimeout(5)
                ->get(rtrim((string) $this->settings->moovBaseUrl, '/').'/sendmsg/api', [
                    'username' => (string) $this->settings->moovUsername,
                    'password' => (string) $this->settings->moovPassword,
                    'apikey' => (string) $this->settings->moovApiKey,
                    'src' => (string) $this->settings->moovSenderId,
                    'dst' => $this->formatRecipient($recipient),
                    'text' => $content,
                    'refnumber' => $refnumber,
                    'type' => 'web',
                ]);
        } catch (ConnectionException $exception) {
            throw MoovAfricaSmsException::unavailable($exception);
        }

        if (! $response->successful()) {
            throw MoovAfricaSmsException::fromErrorCode(
                $response->status(),
                "HTTP {$response->status()}",
            );
        }

        $xml = @simplexml_load_string($response->body());

        if ($xml === false) {
            throw MoovAfricaSmsException::fromInvalidResponse();
        }

        return $xml;
    }
}
