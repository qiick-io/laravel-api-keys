<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\LifetimePolicyContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * @api Issues a new secret for an existing key_prefix and optional grace window.
 *
 * Invalid, negative, or above-max grace hours become 0 (no previous secret). A
 * row whose current secret cannot verify ({@see TokenCodecService::isVerifiableCurrentDigest}:
 * unsupported token version or hash algorithm, or a digest that does not fit the
 * algorithm) also rotates with no grace. A
 * second rotation replaces the previous grace secret — only the secret displaced
 * by the latest rotate stays valid until `previousKeyValidUntil`.
 *
 * Refuses revoked or expired keys, a new expiry that has already passed, and
 * `oauth_grant` rows. Validates `key_prefix`
 * against the codec’s canonical shape (or an accepting legacy matcher at `$now`).
 * A legacy prefix is migrated to a **fresh canonical** token (`issue()`). With
 * `$graceHours` > 0 the old prefix is kept as `previous_key_prefix` so the legacy
 * plaintext keeps working through the normal grace window (the maintainer, 2026-11-22).
 *
 * **Product obligation:** call `rotate` inside a DB transaction with
 * `lockForUpdate` on the key row, then write every returned field **unconditionally**
 * (including nulls when grace is 0). The package does not persist.
 */
final class RotationService
{
    // Pest gives constant declarations no line coverage; RotationServiceTest pins the value.
    public const int DEFAULT_MAX_GRACE_HOURS = 168; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(
        private int $maxGraceHours = self::DEFAULT_MAX_GRACE_HOURS,
        private ?LifetimePolicyContract $lifetimePolicy = null,
    ) {}

    /**
     * @param  int  $graceHours  Prefer values from {@see normalizeGraceHours}
     */
    public function rotate(
        ApiKeyRecordContract $record,
        TokenCodecService $codec,
        ClockContract $clock,
        int $graceHours,
        ?\DateTimeImmutable $newExpiresAt = null,
    ): RotationData {
        $now = $clock->now()->setTimezone(new \DateTimeZone('UTC'));

        if ($record->credentialKind() === CredentialKindEnum::OauthGrant) {
            throw new \InvalidArgumentException('Cannot rotate an OAuth grant API key row.');
        }

        if ($record->revokedAt() !== null) {
            throw new \InvalidArgumentException('Cannot rotate a revoked API key.');
        }

        if ($record->expiresAt() !== null && $now >= $record->expiresAt()) {
            throw new \InvalidArgumentException('Cannot rotate an expired API key.');
        }

        $expiresAt = $newExpiresAt ?? $record->expiresAt();

        if ($expiresAt !== null && $expiresAt <= $now) {
            throw new \InvalidArgumentException('The new API key expiry must be in the future.');
        }

        $shouldResetExpiryNotice = $expiresAt != $record->expiresAt();

        if ($this->lifetimePolicy !== null) {
            LifetimeAssertionService::assertAllows($this->lifetimePolicy, $expiresAt, $now);
        }

        $keyPrefix = $record->keyPrefix();

        if (! $codec->isValidKeyPrefix($keyPrefix, $now)) {
            throw new \InvalidArgumentException(
                'API key prefix is not recognised by the codec (canonical or legacy).',
            );
        }

        $graceHours = self::normalizeGraceHours($graceHours, $this->maxGraceHours);
        $canonical = $codec->isCanonicalKeyPrefix($keyPrefix);
        $issued = $canonical ? $codec->reissueForPrefix($keyPrefix) : $codec->issue();

        // An unverifiable current secret is refused today; never revive it in the grace slot.
        if ($graceHours <= 0 || ! TokenCodecService::isVerifiableCurrentDigest($record->keyHash(), $record->hashAlgorithm(), $record->tokenVersion())) {
            return new RotationData(
                newPlainText: $issued->plainText,
                newKeyPrefix: $issued->keyPrefix,
                newKeyHash: $issued->keyHash,
                previousKeyHash: null,
                previousKeyValidUntil: null,
                lastRotatedAt: $now,
                tokenVersion: $issued->tokenVersion,
                previousKeyPrefix: null,
                hashAlgorithm: $issued->hashAlgorithm,
                expiresAt: $expiresAt,
                shouldResetExpiryNotice: $shouldResetExpiryNotice,
            );
        }

        return new RotationData(
            newPlainText: $issued->plainText,
            newKeyPrefix: $issued->keyPrefix,
            newKeyHash: $issued->keyHash,
            previousKeyHash: $this->graceDigest($record),
            previousKeyValidUntil: $now->add(new \DateInterval('PT'.$graceHours.'H')),
            lastRotatedAt: $now,
            tokenVersion: $issued->tokenVersion,
            previousKeyPrefix: $canonical ? null : $keyPrefix,
            hashAlgorithm: $issued->hashAlgorithm,
            expiresAt: $expiresAt,
            shouldResetExpiryNotice: $shouldResetExpiryNotice,
        );
    }

    /**
     * Rotation is a write. Promote a bare imported SHA-256 digest to its
     * tagged form before storing it in the grace slot.
     */
    private function graceDigest(ApiKeyRecordContract $record): string
    {
        $digest = $record->keyHash();

        if ($record->hashAlgorithm() === TokenCodecService::DEFAULT_HASH_ALGORITHM && preg_match('/\A[0-9a-f]{64}\z/', $digest) === 1) {
            return TokenCodecService::DIGEST_TAG.$digest;
        }

        return $digest;
    }

    /**
     * Config grace as a whole number of hours in `[0, $maxGraceHours]`.
     * Non-integers, negatives, or values above the max → 0 (fail closed: never
     * extend the old secret on a misconfiguration; avoids DateInterval overflow).
     * A negative ceiling also fails closed (`$parsed > $maxGraceHours`).
     */
    public static function normalizeGraceHours(
        mixed $configValue,
        int $maxGraceHours = self::DEFAULT_MAX_GRACE_HOURS,
    ): int {
        if (is_bool($configValue)) {
            return 0;
        }

        // Equivalent mutant: min_range 1 rejects 0 as false, which also normalises to 0.
        $parsed = filter_var(
            $configValue,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]], // @pest-mutate-ignore: IncrementInteger
        );

        if (! is_int($parsed)) {
            return 0;
        }

        if ($parsed > $maxGraceHours) {
            return 0;
        }

        return $parsed;
    }

    public function maxGraceHours(): int
    {
        return $this->maxGraceHours;
    }
}
