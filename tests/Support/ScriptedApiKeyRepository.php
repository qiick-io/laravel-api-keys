<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use DateTimeImmutable;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;

/**
 * Test double for api-keys:notify-expiring: returns fixed lists, including rows a
 * real query would never return (a null expiry), refuses the claims it is told
 * to, and records every claim, release and mark.
 */
final class ScriptedApiKeyRepository implements ApiKeyRepositoryContract
{
    /** @var list<string> */
    public array $claimedPublicIds = [];

    /** @var list<string> */
    public array $releasedPublicIds = [];

    /** @var list<string> */
    public array $markedPublicIds = [];

    /** @var list<int> */
    public array $claimLeaseSeconds = [];

    /**
     * Every claim, release and mark, in call order, as `<call>:<publicId>:<token>`.
     *
     * @var list<string>
     */
    public array $claimTokenCalls = [];

    public ?DateTimeImmutable $expiringFrom = null;

    public ?DateTimeImmutable $expiringUntil = null;

    /**
     * @param  list<ApiKeyRecordContract>  $expiring
     * @param  list<ApiKeyRecordContract>  $activeLegacy
     * @param  list<string>  $lostClaimPublicIds  claims another worker already holds
     * @param  list<string>  $lostMarkPublicIds  claims another run took, or whose expiry changed, before the mark
     * @param  list<string>  $failingWritePublicIds  rows whose mark and release fail like a locked database
     */
    public function __construct(
        private array $expiring = [],
        private array $activeLegacy = [],
        private array $lostClaimPublicIds = [],
        private array $lostMarkPublicIds = [],
        private array $failingWritePublicIds = [],
    ) {}

    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable
    {
        return [];
    }

    public function findByPublicId(string $publicId): ?ApiKeyRecordContract
    {
        return null;
    }

    public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
    {
        $this->expiringFrom = $from;
        $this->expiringUntil = $until;

        return $this->expiring;
    }

    public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
    {
        $this->claimTokenCalls[] = 'mark:'.$record->publicId().':'.$claimToken;
        $this->failWhenScripted($record);

        if (in_array($record->publicId(), $this->lostMarkPublicIds, true)) {
            return false;
        }

        $this->markedPublicIds[] = $record->publicId();

        return true;
    }

    public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
    {
        $this->claimLeaseSeconds[] = $leaseSeconds;
        $this->claimTokenCalls[] = 'claim:'.$record->publicId().':'.$claimToken;

        if (in_array($record->publicId(), $this->lostClaimPublicIds, true)) {
            return false;
        }

        $this->claimedPublicIds[] = $record->publicId();

        return true;
    }

    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void
    {
        $this->claimTokenCalls[] = 'release:'.$record->publicId().':'.$claimToken;
        $this->failWhenScripted($record);
        $this->releasedPublicIds[] = $record->publicId();
    }

    public function findActiveLegacy(): iterable
    {
        return $this->activeLegacy;
    }

    public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void {}

    private function failWhenScripted(ApiKeyRecordContract $record): void
    {
        if (in_array($record->publicId(), $this->failingWritePublicIds, true)) {
            throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked');
        }
    }
}
