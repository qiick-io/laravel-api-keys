<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * @api Warns that a legacy-format key should be rotated before accept_until.
 *
 * Never includes the plaintext secret. Products may replace the class via
 * `api-keys.legacy.warning_notification`.
 */
class ApiKeyLegacyFormatWarningNotification extends ApiKeyNoticeNotification
{
    public readonly \DateTimeImmutable $acceptUntil;

    public function __construct(string $apiKeyId, \DateTimeImmutable $acceptUntil)
    {
        parent::__construct($apiKeyId);
        $this->acceptUntil = $acceptUntil->setTimezone(new \DateTimeZone('UTC'));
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
            ->subject('Legacy API key format ends soon')
            ->line('An API key still uses a legacy token format.');

        return $this->identifyKey($mail)
            ->line('Legacy acceptance ends at: '.$this->acceptUntil->format(\DateTimeInterface::ATOM))
            ->line('Rotate the key before that instant so the grace window covers clients.');
    }

    /**
     * @return array{api_key_id: string, key_prefix: string|null, accept_until: string, token_version: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'api_key_id' => $this->apiKeyId,
            'key_prefix' => $this->record()?->keyPrefix(),
            'accept_until' => $this->acceptUntil->format(\DateTimeInterface::ATOM),
            'token_version' => 0,
        ];
    }
}
