<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Closure;
use DateTimeImmutable;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;

/**
 * Test double that simulates a second request arriving while the first one is
 * still being verified: the first key lookup runs the injected request before
 * returning its candidates, like a slow database under parallel traffic.
 */
final class ReentrantApiKeyRepository implements ApiKeyRepositoryContract
{
    private ?Closure $concurrentRequest = null;

    public function __construct(
        private ApiKeyRepositoryContract $inner,
    ) {}

    public function interleave(Closure $concurrentRequest): void
    {
        $this->concurrentRequest = $concurrentRequest;
    }

    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable
    {
        $concurrentRequest = $this->concurrentRequest;
        $this->concurrentRequest = null;

        if ($concurrentRequest !== null) {
            $concurrentRequest();
        }

        return $this->inner->findCandidatesByPrefix($keyPrefix);
    }

    public function findByPublicId(string $publicId): ?ApiKeyRecordContract
    {
        return $this->inner->findByPublicId($publicId);
    }

    public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
    {
        return $this->inner->expiringUnnotified($from, $until);
    }

    public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
    {
        return $this->inner->markExpiryNotified($record, $notifiedAt, $claimToken);
    }

    public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
    {
        return $this->inner->claimExpiryNotice($record, $now, $leaseSeconds, $claimToken);
    }

    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void
    {
        $this->inner->releaseExpiryNotice($record, $claimToken);
    }

    public function findActiveLegacy(): iterable
    {
        return $this->inner->findActiveLegacy();
    }

    public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void
    {
        $this->inner->recordUsage($record, $ip, $userAgent, $usedAt);
    }
}
