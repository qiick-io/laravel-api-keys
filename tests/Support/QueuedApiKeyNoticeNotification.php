<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification;

/** Uses the same single test channel for either kind of notice. */
final class QueuedApiKeyNoticeNotification extends ApiKeyExpiringNotification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['api-key-notice-test'];
    }
}
