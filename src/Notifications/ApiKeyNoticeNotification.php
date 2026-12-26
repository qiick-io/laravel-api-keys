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
    /** Enough to recognise a key; too short for a message to the administrators who also get the notice. */
    private const int NAME_MAX_LENGTH = 80; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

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

        // The views render literal text. Keep the name on one short line and identify
        // it as free text because notices may reach recipients who did not choose it.
        $name = mb_strimwidth(preg_replace('/\s+/u', ' ', $record->name()) ?? '', 0, self::NAME_MAX_LENGTH, '…', 'UTF-8');

        if ($name !== '') {
            $mail->line('Key name (free text): '.$name);
        }

        return $mail->line('Prefix: '.$record->keyPrefix());
    }
}
