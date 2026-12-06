<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Qiick\ApiKeys\ExpiryNoticeClaimSqlService;

/**
 * @api Product binds the persistence adapter.
 */
interface ApiKeyRepositoryContract
{
    /**
     * Candidates whose `key_prefix` matches, or whose `previous_key_prefix`
     * matches inside the grace window (`previous_key_valid_until`).
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable;

    /** Resolve the public UUID when a notice renders, including on a queue worker. */
    public function findByPublicId(string $publicId): ?ApiKeyRecordContract;

    /**
     * Persist last_used_* via saveQuietly; must not bump updated_at.
     * The package supplies UTC and a valid UTF-8 user agent of at most 512
     * characters, or null when the user agent cannot be stored.
     */
    public function recordUsage(
        ApiKeyRecordContract $record,
        ?string $ip,
        ?string $userAgent,
        \DateTimeImmutable $usedAt,
    ): void;

    /**
     * Non-revoked `api_key` rows with `$from < expires_at <= $until` and null
     * `expiry_notified_at`. Both bounds are UTC.
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function expiringUnnotified(\DateTimeImmutable $from, \DateTimeImmutable $until): iterable;

    /**
     * Final success stamp: set `expiry_notified_at` and clear the claim
     * (`expiry_notice_claimed_at`, `expiry_notice_claim_token`), only while the
     * row still holds this claim's token and the `expires_at` the record was
     * selected with ({@see ExpiryNoticeClaimSqlService::markNotified()}). Call only
     * after a successful send.
     *
     * @return bool false when the claim was taken by another run (its lease
     *              expired) or a rotation changed `expires_at`: nothing is stamped
     */
    public function markExpiryNotified(ApiKeyRecordContract $record, \DateTimeImmutable $notifiedAt, string $claimToken): bool;

    /**
     * Atomic claim lease ({@see ExpiryNoticeClaimSqlService::claim()}): set
     * `expiry_notice_claimed_at` to `$now` and `expiry_notice_claim_token` to
     * `$claimToken`. Wins when the row is still non-revoked, the notice is unsent,
     * the row still has the `expires_at` the record was selected with, and it is
     * either unclaimed or the prior claim is older than `$leaseSeconds`.
     * Claim before send;
     * {@see releaseExpiryNotice()} on send failure; {@see markExpiryNotified()}
     * after success, both with the same token.
     */
    public function claimExpiryNotice(
        ApiKeyRecordContract $record,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        string $claimToken,
    ): bool;

    /**
     * Clear the claim after a failed send so the next run can reclaim at once
     * (without waiting for the lease), only while the row still holds this
     * claim's token and selected `expires_at` ({@see ExpiryNoticeClaimSqlService::release()}).
     */
    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void;

    /**
     * Non-revoked `api_key` rows still on token_version 0 (product legacy format).
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function findActiveLegacy(): iterable;
}
