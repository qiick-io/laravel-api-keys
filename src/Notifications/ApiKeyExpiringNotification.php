<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * @api Default mail + database notice that an API key will expire soon.
 *
 * Products replace the class via `api-keys.expiry.notification`. Never includes
 * the plaintext secret.
 */
class ApiKeyExpiringNotification extends ApiKeyNoticeNotification
{
    public readonly \DateTimeImmutable $expiresAt;

    public function __construct(string $apiKeyId, \DateTimeImmutable $expiresAt)
    {
        parent::__construct($apiKeyId);
        $this->expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('API key expiring soon')
            ->line('An API key is approaching its expiry.');

        return $this->identifyKey($mail)
            ->line('Expires at: '.$this->expiresAt->format(\DateTimeInterface::ATOM));
    }

    /**
     * @return array{api_key_id: string, key_prefix: string|null, expires_at: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'api_key_id' => $this->apiKeyId,
            'key_prefix' => $this->record()?->keyPrefix(),
            'expires_at' => $this->expiresAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
