<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Jobs;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Collection;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;
use Qiick\ApiKeys\Events\ApiKeyExpiryNoticeSentEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyFormatWarningSentEvent;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\NoticeDeliveryStatusService;
use Throwable;
use UnitEnum;

/**
 * Claims one notice in the worker, so queue wait time does not consume its lease.
 * The existing success markers make overlapping jobs and successful replays no-ops.
 *
 * @internal
 */
final class DeliverApiKeyNoticeJob extends SendQueuedNotifications
{
    /** 128 random bits per expiry claim. */
    private const int CLAIM_TOKEN_BYTES = 16;

    public ?string $deliveryTrackingId = null;

    /**
     * @param  list<ExpiryRecipientEnum>  $roles
     */
    public function __construct(
        Notification $notification,
        private readonly string $publicId,
        private readonly DateTimeImmutable $deadline,
        private readonly array $roles,
        private readonly int $leaseSeconds,
        private readonly bool $isLegacyWarning,
    ) {
        parent::__construct(new Collection, $notification);

        // Laravel's Queueable properties hold settings for the whole notification.
        /** @var array{connection?: string|UnitEnum|null, queue?: string|UnitEnum|null, delay?: DateInterval|DateTimeInterface|array<mixed>|int|null, middleware?: list<object|string>} $settings */
        $settings = get_object_vars($notification);
        $delay = $settings['delay'] ?? null;

        $this->onConnection($settings['connection'] ?? null)
            ->onQueue($settings['queue'] ?? null)
            ->delay(is_array($delay) ? null : $delay)
            ->through($settings['middleware'] ?? []);
    }

    public function handle(NotificationDispatcher $notifications): void
    {
        $this->recordOutcome(isDelivered: false);
        $repository = app(ApiKeyRepositoryContract::class);
        $clock = app(ClockContract::class);
        $now = $clock->now()->setTimezone(new DateTimeZone('UTC'));
        $record = $repository->findByPublicId($this->publicId);

        if ($record === null || $record->revokedAt() !== null || $record->credentialKind() !== CredentialKindEnum::ApiKey || $now >= $this->deadline) {
            return;
        }

        if ($this->isLegacyWarning) {
            if ($record->tokenVersion() !== 0 || LegacyCutoffService::parse(config('api-keys.legacy.accept_until')) != $this->deadline) {
                return;
            }
        } elseif ($record->expiresAt() != $this->deadline) {
            return;
        }

        $recipients = iterator_to_array(app(ExpiryRecipientResolverContract::class)->recipientsFor($record, $this->roles), false);
        $now = $clock->now()->setTimezone(new DateTimeZone('UTC'));

        if ($recipients === [] || $now >= $this->deadline) {
            return;
        }

        $events = app(Dispatcher::class);

        if ($this->isLegacyWarning) {
            $gate = app(LegacyFormatWarningGateContract::class);
            $key = LegacyCutoffService::warningKey($this->publicId, $this->deadline);
            $owner = $gate->claim($key, $this->leaseSeconds);

            if ($owner === null) {
                return;
            }

            try {
                $notifications->sendNow($recipients, $this->notification);
                $this->recordOutcome(isDelivered: true);
            } catch (Throwable $exception) {
                $gate->release($key, $owner);

                throw $exception;
            }

            $gate->markSent($key, $owner);
            $events->dispatch(new ApiKeyLegacyFormatWarningSentEvent($this->publicId, $this->deadline, $now, $record->organisationId()));

            return;
        }

        $token = bin2hex(app(RandomSourceContract::class)->bytes(self::CLAIM_TOKEN_BYTES));

        if (! $repository->claimExpiryNotice($record, $now, $this->leaseSeconds, $token)) {
            return;
        }

        try {
            $notifications->sendNow($recipients, $this->notification);
            $this->recordOutcome(isDelivered: true);
        } catch (Throwable $exception) {
            $repository->releaseExpiryNotice($record, $token);

            throw $exception;
        }

        $repository->markExpiryNotified($record, $now, $token);
        $events->dispatch(new ApiKeyExpiryNoticeSentEvent($this->publicId, $this->deadline, $now, $record->organisationId()));
    }

    private function recordOutcome(bool $isDelivered): void
    {
        if ($this->deliveryTrackingId !== null) {
            app(NoticeDeliveryStatusService::class)->recordOutcome($this->deliveryTrackingId, $isDelivered);
        }
    }
}
