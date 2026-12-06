<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;

/**
 * @internal Resolves display data when a notice renders so its queued payload
 * carries the public key ID and deadline without serialising the credential.
 */
abstract class ApiKeyNoticeNotification extends Notification
{
    public function __construct(public readonly string $apiKeyId) {}

    protected function record(): ?ApiKeyRecordContract
    {
        return app(ApiKeyRepositoryContract::class)->findByPublicId($this->apiKeyId);
    }

    protected function identifyKey(MailMessage $mail): MailMessage
    {
        $record = $this->record();

        if ($record === null) {
            return $mail->line('Key ID: '.$this->apiKeyId);
        }

        $name = self::literalMarkdown($record->name());

        if ($name !== '') {
            $mail->line('Name: '.$name);
        }

        return $mail->line('Prefix: '.$record->keyPrefix());
    }

    /**
     * Names are user-supplied. Keep each one on a single line and escape
     * Markdown punctuation so it cannot change the contents of the notice.
     */
    private static function literalMarkdown(string $text): string
    {
        $singleLine = preg_replace('/\s+/u', ' ', $text) ?? '';

        // The fixed byte pattern has no UTF-8 validation or recursive matches.
        return preg_replace('/([\\\\`*_{}\[\]()<>#+\-.!|~])/', '\\\\$1', $singleLine) ?? ''; // @pest-mutate-ignore: EmptyStringToNotEmpty
    }
}
