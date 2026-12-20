<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Settings\Settings\IntegrationsSettings;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use RuntimeException;

class FirebaseMessagingClient
{
    public function __construct(private readonly IntegrationsSettings $settings) {}

    public function isServerConfigured(): bool
    {
        return $this->settings->firebasePushEnabled
            && $this->serviceAccount() !== null;
    }

    /** @param array{title: string, body: string, link?: string, icon?: string, badge?: string, tag?: string, data?: array<string, string>, platform?: string} $message */
    public function send(string $token, array $message): bool
    {
        if ($token === '') {
            return false;
        }

        try {
            $messaging = $this->messaging();
            $cloudMessage = $this->prepareMessage(CloudMessage::new()->withToken($token), $message);
            $messaging->send($cloudMessage);

            return true;
        } catch (NotFound|SenderIdMismatch) {
            return false;
        }
    }

    /**
     * Envoie une campagne FCM à un topic. Retourne l'identifiant de message
     * FCM en cas d'acceptation ; lève une exception sinon.
     *
     * @param  array{title: string, body: string, data?: array<string, string>, platform?: string}  $message
     */
    public function sendToTopic(string $topic, array $message): string
    {
        if ($topic === '') {
            throw new RuntimeException('An FCM topic cannot be empty.');
        }

        $messaging = $this->messaging();
        $cloudMessage = $this->prepareMessage(CloudMessage::new()->withTopic($topic), $message);
        $result = $messaging->send($cloudMessage);

        $messageId = $result['name'] ?? $result['messageId'] ?? null;

        if (! is_string($messageId) || $messageId === '') {
            throw new RuntimeException('FCM did not return a message identifier.');
        }

        return $messageId;
    }

    /** @param array{title: string, body: string, link?: string, icon?: string, badge?: string, tag?: string, data?: array<string, string>, platform?: string} $message */
    private function prepareMessage(CloudMessage $cloudMessage, array $message): CloudMessage
    {
        $cloudMessage = $cloudMessage->withNotification([
            'title' => $message['title'],
            'body' => $message['body'],
        ]);

        /** @var array<non-empty-string, string> $filteredData */
        $filteredData = [];
        foreach ($message['data'] ?? [] as $key => $value) {
            if ($key !== '') {
                /** @var non-empty-string $safeKey */
                $safeKey = $key;
                $filteredData[$safeKey] = (string) $value;
            }
        }

        if ($filteredData !== []) {
            $cloudMessage = $cloudMessage->withData($filteredData);
        }

        if (($message['platform'] ?? null) === 'android') {
            $cloudMessage = $cloudMessage->withAndroidConfig([
                'priority' => 'high',
                'notification' => ['channel_id' => 'kora_ops_alerts'],
            ]);
        } elseif (($message['platform'] ?? null) === 'ios') {
            $cloudMessage = $cloudMessage->withApnsConfig([
                'headers' => ['apns-priority' => '10'],
                'payload' => ['aps' => ['sound' => 'default']],
            ]);
        } elseif (($message['platform'] ?? null) === 'web') {
            $cloudMessage = $cloudMessage->withWebPushConfig($this->webPushConfig($message));
        } elseif (isset($message['link'])) {
            $cloudMessage = $cloudMessage->withWebPushConfig([
                'fcm_options' => ['link' => $this->requireNonEmptyLink($message['link'])],
            ]);
        }

        return $cloudMessage;
    }

    /**
     * Options Web Push : icône, badge et tag d'affichage système, lien interne.
     * `silent` n'est jamais forcé : le son reste celui du navigateur et de l'OS.
     *
     * @param  array{title: string, body: string, link?: string, icon?: string, badge?: string, tag?: string}  $message
     * @return array<string, mixed>
     */
    private function webPushConfig(array $message): array
    {
        $config = [
            'headers' => ['Urgency' => 'high'],
            'notification' => array_filter([
                'title' => $message['title'],
                'body' => $message['body'],
                'icon' => $message['icon'] ?? null,
                'badge' => $message['badge'] ?? null,
                'tag' => $message['tag'] ?? null,
            ], static fn (?string $value): bool => $value !== null && $value !== ''),
        ];

        if (isset($message['link'])) {
            $config['fcm_options'] = ['link' => $this->requireNonEmptyLink($message['link'])];
        }

        return $config;
    }

    private function messaging(): Messaging
    {
        if (! $this->settings->firebasePushEnabled || $this->serviceAccount() === null) {
            throw new RuntimeException('Firebase push is not configured.');
        }

        return (new Factory)
            ->withServiceAccount($this->serviceAccount())
            ->createMessaging();
    }

    /** @return non-empty-string */
    private function requireNonEmptyLink(string $link): string
    {
        if ($link === '') {
            throw new RuntimeException('A Web Push link cannot be empty.');
        }

        return $link;
    }

    /** @return array<string, mixed>|null */
    private function serviceAccount(): ?array
    {
        if (blank($this->settings->firebaseProjectId) || blank($this->settings->firebaseServiceAccountJson)) {
            return null;
        }

        $serviceAccount = json_decode($this->settings->firebaseServiceAccountJson, true);

        if (
            ! is_array($serviceAccount)
            || ($serviceAccount['type'] ?? null) !== 'service_account'
            || ($serviceAccount['project_id'] ?? null) !== $this->settings->firebaseProjectId
            || blank($serviceAccount['client_email'] ?? null)
            || blank($serviceAccount['private_key'] ?? null)
        ) {
            throw new RuntimeException('The Firebase service account settings are incomplete or inconsistent.');
        }

        return $serviceAccount;
    }
}
