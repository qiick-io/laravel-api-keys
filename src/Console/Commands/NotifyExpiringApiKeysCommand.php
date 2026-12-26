<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Notification;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;
use Qiick\ApiKeys\Events\ApiKeyExpiryNoticeSentEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyFormatWarningSentEvent;
use Qiick\ApiKeys\Jobs\DeliverApiKeyNoticeJob;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\NoticeDeliveryStatusService;

/**
 * @api Daily idempotent expiry notices and legacy-format warnings ahead of the cut-off.
 *
 * Expiry: non-revoked `api_key` rows with `expires_at` within
 * `api-keys.expiry.notice_days` and null `expiry_notified_at`.
 * Claim takes a lease on `expiry_notice_claimed_at` (app clock, not DB
 * `NOW()`) with a fresh `expiry_notice_claim_token`, for the `expires_at` it
 * selected; success stamps `expiry_notified_at` with the same token. A dead worker after claim
 * is reclaimable once `api-keys.expiry.claim_lease_seconds` elapses. Keep
 * that lease above worst-case send latency, and keep worker clocks on
 * shared NTP UTC — skew or a send longer than the lease can double-notify.
 *
 * Legacy format: when `now` is within `api-keys.legacy.warn_days_before` of
 * `accept_until`, warns owners of active `token_version` 0 rows once per
 * key/cut-off via {@see LegacyFormatWarningGateContract}, with the same protocol and
 * the same lease: resolve recipients, claim, send, then mark sent or release.
 */
final class NotifyExpiringApiKeysCommand extends Command
{
    /** 128 random bits per claim token, written as 32 hex characters. */
    private const int CLAIM_TOKEN_BYTES = 16; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    protected $signature = 'api-keys:notify-expiring';

    protected $description = 'Notify recipients about API keys nearing expiry and legacy-format EOL';

    public function handle(
        ApiKeyRepositoryContract $repository,
        ExpiryRecipientResolverContract $recipientResolver,
        ClockContract $clock,
        Dispatcher $events,
        LegacyFormatWarningGateContract $legacyWarningGate,
        RandomSourceContract $random,
    ): int {
        $noticeDays = $this->validatedWholeNumber('api-keys.expiry.notice_days', 0);

        if ($noticeDays === null) {
            return self::FAILURE;
        }

        $leaseSeconds = $this->validatedWholeNumber('api-keys.expiry.claim_lease_seconds', 1);

        if ($leaseSeconds === null) {
            return self::FAILURE;
        }

        $now = $clock->now()->setTimezone(new \DateTimeZone('UTC'));
        /** @var ApiKeysServiceProvider $provider registers this command, so it is loaded */
        $provider = $this->laravel->getProvider(ApiKeysServiceProvider::class);

        try {
            $roles = $provider->configuredExpiryRecipients();
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $notificationClass = config('api-keys.expiry.notification');

        if (! is_string($notificationClass) || ! class_exists($notificationClass)) {
            $this->error('api-keys.expiry.notification must be a notification class.');

            return self::FAILURE;
        }

        $notified = $this->sendExpiryNotices(
            $repository,
            $recipientResolver,
            $events,
            $random,
            $clock,
            $notificationClass,
            $roles,
            $now,
            $now->add(new \DateInterval('P'.$noticeDays.'D')),
            $leaseSeconds,
        );
        $this->info("Expiry notices sent: {$notified['sent']}");

        if (is_a($notificationClass, ShouldQueue::class, true)) {
            $this->info("Expiry notices queued: {$notified['queued']}");
        }

        $legacyWarned = $this->sendLegacyFormatWarnings(
            $repository,
            $recipientResolver,
            $legacyWarningGate,
            $events,
            $roles,
            $clock,
            $now,
            $leaseSeconds,
        );
        $warningClass = config('api-keys.legacy.warning_notification');
        $this->info("Legacy-format warnings sent: {$legacyWarned['sent']}");

        if (is_string($warningClass) && is_a($warningClass, ShouldQueue::class, true)) {
            $this->info("Legacy-format warnings queued: {$legacyWarned['queued']}");
        }

        return $this->hasOnlyFailures($notified) || $this->hasOnlyFailures($legacyWarned) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Whether notices were due and none went out: a broken channel, not one bad recipient.
     *
     * @param  array{sent: int, queued: int, failed: int}  $outcome
     */
    private function hasOnlyFailures(array $outcome): bool
    {
        return $outcome['failed'] > 0 && $outcome['sent'] + $outcome['queued'] === 0;
    }

    /**
     * What the output says about a send that failed: a stable code and the
     * exception class. Never the message: a mail transport puts recipient
     * addresses and server replies there, and this output lands in cron logs.
     */
    private function failureCode(\Throwable $exception): string
    {
        return 'notification_failed ('.$exception::class.')';
    }

    /**
     * Drops the claim of a send that failed. A store error here must not stop
     * the run: the lease lapses on its own.
     *
     * @param  \Closure(): void  $release
     */
    private function releaseClaim(\Closure $release, string $publicId): void
    {
        try {
            $release();
        } catch (\Throwable $exception) {
            $this->error('The claim for '.$publicId.' could not be released and lapses with its lease: release_failed ('.$exception::class.')');
        }
    }

    /**
     * The notice is sent and recorded by now: a listener that throws must not
     * stop the run or make the notice count as failed.
     */
    private function announceSent(Dispatcher $events, ApiKeyExpiryNoticeSentEvent|ApiKeyLegacyFormatWarningSentEvent $event): void
    {
        try {
            $events->dispatch($event);
        } catch (\Throwable $exception) {
            $this->error('A listener for the sent notice of '.$event->apiKeyId.' failed: listener_failed ('.$exception::class.')');
        }
    }

    /**
     * The queue worker owns the delivery claim and records successful sends.
     *
     * @param  list<ExpiryRecipientEnum>  $roles
     * @return 'sent'|'queued'|null
     */
    private function queueNotice(
        ShouldQueue $notification,
        string $publicId,
        \DateTimeImmutable $deadline,
        array $roles,
        int $leaseSeconds,
        bool $isLegacyWarning,
    ): ?string {
        if (! $notification instanceof LaravelNotification) {
            throw new \InvalidArgumentException('A queued API key notice must be a Laravel notification.');
        }

        $job = new DeliverApiKeyNoticeJob(
            $notification, $publicId, $deadline, $roles, $leaseSeconds, $isLegacyWarning,
        );
        $connection = $job->connection ?? config()->string('queue.default');

        $bus = app(BusDispatcher::class);

        if (config('queue.connections.'.$connection.'.driver') !== 'sync') {
            $bus->dispatch($job);

            return 'queued';
        }

        return app(NoticeDeliveryStatusService::class)->dispatch($bus, $job);
    }

    /**
     * The value at `$key` when it is an integer of at least `$minimum`;
     * otherwise prints the error and returns null.
     */
    private function validatedWholeNumber(string $key, int $minimum): ?int
    {
        $value = filter_var(
            config($key),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $minimum]],
        );

        if (! is_int($value)) {
            $this->error("{$key} must be an integer >= {$minimum}.");

            return null;
        }

        return $value;
    }

    /**
     * Handles at most one expiry notice per key expiring before `$until`.
     *
     * @param  list<ExpiryRecipientEnum>  $roles
     * @return array{sent: int, queued: int, failed: int}
     */
    private function sendExpiryNotices(
        ApiKeyRepositoryContract $repository,
        ExpiryRecipientResolverContract $recipientResolver,
        Dispatcher $events,
        RandomSourceContract $random,
        ClockContract $clock,
        string $notificationClass,
        array $roles,
        \DateTimeImmutable $now,
        \DateTimeImmutable $until,
        int $leaseSeconds,
    ): array {
        $notified = ['sent' => 0, 'queued' => 0, 'failed' => 0];
        $claimsTried = 0;
        $claimsWon = 0;

        foreach ($repository->expiringUnnotified($now, $until) as $record) {
            $expiresAt = $record->expiresAt();

            if ($expiresAt === null || $expiresAt <= $now || $expiresAt > $until) {
                continue;
            }

            try {
                $recipients = iterator_to_array($recipientResolver->recipientsFor($record, $roles), false);
                $claimedAt = $clock->now()->setTimezone($now->getTimezone());

                if ($recipients === [] || $expiresAt <= $claimedAt) {
                    continue;
                }

                $expiresAt = $expiresAt->setTimezone($now->getTimezone());

                if (is_a($notificationClass, ShouldQueue::class, true)) {
                    $action = $this->queueNotice(
                        new $notificationClass($record->publicId(), $expiresAt),
                        $record->publicId(),
                        $expiresAt,
                        $roles,
                        $leaseSeconds,
                        isLegacyWarning: false,
                    );

                    if ($action !== null) {
                        $notified[$action]++;
                    }

                    continue;
                }

                // A fresh time and token keep each claim independent of earlier sends in the run.
                $claimToken = bin2hex($random->bytes(self::CLAIM_TOKEN_BYTES));
                $claimsTried++;

                if (! $repository->claimExpiryNotice($record, $claimedAt, $leaseSeconds, $claimToken)) {
                    continue;
                }

                $claimsWon++;
            } catch (\Throwable $exception) {
                $notified['failed']++;
                $this->error('Expiry notice failed for '.$record->publicId().': '.$this->failureCode($exception));

                continue;
            }

            try {
                Notification::send($recipients, new $notificationClass($record->publicId(), $expiresAt));
            } catch (\Throwable $exception) {
                $notified['failed']++;
                $this->error('Expiry notice failed for '.$record->publicId().': '.$this->failureCode($exception));
                $this->releaseClaim(fn () => $repository->releaseExpiryNotice($record, $claimToken), $record->publicId());

                continue;
            }

            try {
                if (! $repository->markExpiryNotified($record, $claimedAt, $claimToken)) {
                    $this->warn('Expiry notice for '.$record->publicId().' was sent, but its claim was taken by another run or the key\'s expiry changed: not marked as notified.');
                }
            } catch (\Throwable $exception) {
                $notified['failed']++;
                $this->error('Expiry notice for '.$record->publicId().' was sent, but recording it failed and it may be sent again: recording_failed ('.$exception::class.')');

                continue;
            }

            $notified['sent']++;
            $this->announceSent($events, new ApiKeyExpiryNoticeSentEvent(
                apiKeyId: $record->publicId(),
                expiresAt: $expiresAt,
                notifiedAt: $claimedAt,
                organisationId: $record->organisationId(),
            ));
        }

        // A widespread binding mismatch and a race can both leave no claims.
        if ($claimsTried > 0 && $claimsWon === 0) {
            $this->warn("None of the {$claimsTried} expiry notices could be claimed. Keys may have been revoked, rotated, or claimed by another run. Check the expires_at binding format and time zone (see ExpiryNoticeClaimSqlService::expiryWindow()).");
        }

        return $notified;
    }

    /**
     * @param  list<ExpiryRecipientEnum>  $roles
     * @return array{sent: int, queued: int, failed: int}
     */
    private function sendLegacyFormatWarnings(
        ApiKeyRepositoryContract $repository,
        ExpiryRecipientResolverContract $recipientResolver,
        LegacyFormatWarningGateContract $legacyWarningGate,
        Dispatcher $events,
        array $roles,
        ClockContract $clock,
        \DateTimeImmutable $now,
        int $leaseSeconds,
    ): array {
        $warned = ['sent' => 0, 'queued' => 0, 'failed' => 0];

        // Boot already refused an invalid value, so parse() cannot throw here.
        $acceptUntil = LegacyCutoffService::parse(config('api-keys.legacy.accept_until'));

        if ($acceptUntil === null) {
            return $warned;
        }

        /** @var ApiKeysServiceProvider $provider registers this command, so it is loaded */
        $provider = $this->laravel->getProvider(ApiKeysServiceProvider::class);

        // 0 (validated >= 0 at boot) leaves an empty window, which warns nobody.
        $windowStart = $acceptUntil->modify('-'.$provider->wholeNumberSetting('api-keys.legacy.warn_days_before', 0).' days');

        if ($now < $windowStart || $now >= $acceptUntil) {
            return $warned;
        }

        $notificationClass = config('api-keys.legacy.warning_notification');

        if (! is_string($notificationClass) || ! class_exists($notificationClass)) {
            $this->error('api-keys.legacy.warning_notification must be a notification class.');

            return $warned;
        }

        foreach ($repository->findActiveLegacy() as $record) {
            $idempotencyKey = LegacyCutoffService::warningKey($record->publicId(), $acceptUntil);

            try {
                // A key with no recipient yet must stay claimable.
                $recipients = iterator_to_array($recipientResolver->recipientsFor($record, $roles), false);
                $claimedAt = $clock->now()->setTimezone($now->getTimezone());

                if ($recipients === [] || $claimedAt >= $acceptUntil) {
                    continue;
                }

                $leaseOwner = $legacyWarningGate->claim($idempotencyKey, $leaseSeconds);

                if ($leaseOwner === null) {
                    continue;
                }
            } catch (\Throwable $exception) {
                $warned['failed']++;
                $this->error('Legacy-format warning failed for '.$record->publicId().': '.$this->failureCode($exception));

                continue;
            }

            $deadline = $acceptUntil->setTimezone($now->getTimezone());

            if (is_a($notificationClass, ShouldQueue::class, true)) {
                try {
                    // Skip sent warnings without holding a lease during the queue wait.
                    $legacyWarningGate->release($idempotencyKey, $leaseOwner);
                    $action = $this->queueNotice(
                        new $notificationClass($record->publicId(), $deadline),
                        $record->publicId(),
                        $deadline,
                        $roles,
                        $leaseSeconds,
                        isLegacyWarning: true,
                    );

                    if ($action !== null) {
                        $warned[$action]++;
                    }
                } catch (\Throwable $exception) {
                    $warned['failed']++;
                    $this->error('Legacy-format warning failed for '.$record->publicId().': '.$this->failureCode($exception));
                }

                continue;
            }

            try {
                Notification::send($recipients, new $notificationClass($record->publicId(), $deadline));
            } catch (\Throwable $exception) {
                $warned['failed']++;
                $this->error('Legacy-format warning failed for '.$record->publicId().': '.$this->failureCode($exception));
                $this->releaseClaim(fn () => $legacyWarningGate->release($idempotencyKey, $leaseOwner), $record->publicId());

                continue;
            }

            try {
                $legacyWarningGate->markSent($idempotencyKey, $leaseOwner);
            } catch (\Throwable $exception) {
                $warned['failed']++;
                $this->error('Legacy-format warning for '.$record->publicId().' was sent, but recording it failed and it may be sent again: recording_failed ('.$exception::class.')');

                continue;
            }

            $warned['sent']++;
            $this->announceSent($events, new ApiKeyLegacyFormatWarningSentEvent(
                apiKeyId: $record->publicId(),
                acceptUntil: $deadline,
                warnedAt: $claimedAt,
                organisationId: $record->organisationId(),
            ));
        }

        return $warned;
    }
}
