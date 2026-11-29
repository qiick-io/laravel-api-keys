<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;

/**
 * @api Default mail + database notice that an API key will expire soon.
 *
 * Products replace the class via `api-keys.expiry.notification`. Never includes
 * the plaintext secret.
 */
class ApiKeyExpiringNotification extends Notification
{
    public function __construct(
        public ApiKeyRecordContract $record,
        public \DateTimeImmutable $expiresAt,
    ) {}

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
        $description = $this->record->description();

        // The prefix tells keys apart, but people recognise the description they gave the key.
        if ($description !== null && $description !== '') {
            $mail->line('Name: '.self::literalMarkdown($description));
        }

        return $mail
            ->line('Prefix: '.$this->record->keyPrefix())
            ->line('Expires at: '.$this->expiresAt->format(\DateTimeInterface::ATOM));
    }

    /**
     * Mail lines are rendered as Markdown, and anyone who can name a key
     * writes this text: every Markdown character is escaped and line breaks
     * become spaces, so a description can neither add a link nor a heading.
     * Blade escapes the HTML.
     */
    private static function literalMarkdown(string $text): string
    {
        // preg_replace() returns null only on a PCRE error, which these fixed patterns never raise.
        $singleLine = preg_replace('/\s+/u', ' ', $text) ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty

        return preg_replace('/([\\\\`*_{}\[\]()<>#+\-.!|~])/', '\\\\$1', $singleLine) ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
    }

    /**
     * @return array{api_key_id: string, key_prefix: string, expires_at: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'api_key_id' => $this->record->publicId(),
            'key_prefix' => $this->record->keyPrefix(),
            'expires_at' => $this->expiresAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
