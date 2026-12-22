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
        $mail->view ??= ['html' => 'api-keys::notice-html', 'text' => 'api-keys::notice-text'];

        if ($record === null) {
            return $mail->line('Key ID: '.$this->apiKeyId);
        }

        // The views render literal text. Keep a user-supplied name on one line.
        $name = preg_replace('/\s+/u', ' ', $record->name()) ?? '';

        if ($name !== '') {
            $mail->line('Name: '.$name);
        }

        return $mail->line('Prefix: '.$record->keyPrefix());
    }
}
