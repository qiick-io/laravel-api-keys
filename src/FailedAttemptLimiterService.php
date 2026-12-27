<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\AttemptLimiterContract;

/**
 * @api Pre-auth limit on failed guesses (unknown or invalid tokens) per client IP.
 *
 * Buckets IPv4 by full address (/32) and IPv6 by /64. IPv4-mapped IPv6
 * (::ffff:a.b.c.d) is expanded via {@see IpAllowlistService::expandMapped} before
 * bucketing so dual-stack clients share the IPv4 bucket (not a single `v6:::`).
 * Null, empty and unparseable client IPs share one fallback bucket so every
 * failed guess is counted without making a cache key from an invalid address.
 *
 * `maxPerMinute` accepts 1–600 per client IP and defaults to 20. See the
 * README for NAT and shared-egress lockout risk.
 *
 * Optional second tier: `maxPerMinutePerIpv6Slash48` (null, the default, is
 * off; otherwise at least 1) also caps failures across a whole IPv6 /48, the usual size of a single allocation. Without it, an
 * attacker holding a /48 gets 65,536 separate /64 buckets.
 */
final class FailedAttemptLimiterService
{
    /** @internal Shared with deployment configuration validation. */
    public const int MAX_ATTEMPTS_PER_MINUTE = 600;

    private const string UNRESOLVED_CLIENT_BUCKET_KEY = 'api-keys:v1:failures:unknown';

    /**
     * @throws \InvalidArgumentException when the per-IP limit is outside the deployment range
     * @throws \InvalidArgumentException when the /48 limit is below one (leave it null to turn the tier off)
     */
    public function __construct(
        private AttemptLimiterContract $limiter,
        private int $maxPerMinute = 20,
        private IpAllowlistService $ipAllowlist = new IpAllowlistService,
        private ?int $maxPerMinutePerIpv6Slash48 = null,
    ) {
        if ($maxPerMinute < 1 || $maxPerMinute > self::MAX_ATTEMPTS_PER_MINUTE) {
            throw new \InvalidArgumentException('maxPerMinute must be between 1 and '.self::MAX_ATTEMPTS_PER_MINUTE.'.');
        }

        if ($maxPerMinutePerIpv6Slash48 !== null && $maxPerMinutePerIpv6Slash48 < 1) {
            throw new \InvalidArgumentException('maxPerMinutePerIpv6Slash48 must be at least 1, or null to turn the /48 tier off.');
        }
    }

    /**
     * True once any of the client's buckets reaches or exceeds its limit of failed guesses.
     * Only reads the counters: a request still being verified takes no slot.
     */
    public function isBlocked(?string $clientIp): bool
    {
        foreach ($this->limitsByBucketKey($clientIp) as $bucket => $maxAttempts) {
            if ($this->limiter->remaining($bucket, $maxAttempts) <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts a failed guess in every bucket of the client with one atomic
     * increment each, and returns false when any went over its limit; the
     * caller then answers `rate_limited` instead of `invalid_token`, so
     * guesses past the limit teach an attacker nothing even when they race.
     */
    public function countFailure(?string $clientIp): bool
    {
        $isWithinLimits = true;

        foreach ($this->limitsByBucketKey($clientIp) as $bucket => $maxAttempts) {
            // Every tier counts, even once another tier is over.
            $isWithinLimits = $this->limiter->hit($bucket, RateLimitDecisionData::MINUTE_WINDOW_SECONDS) <= $maxAttempts && $isWithinLimits;
        }

        return $isWithinLimits;
    }

    public function availableIn(?string $clientIp): int
    {
        $secondsLeft = 0;

        foreach (array_keys($this->limitsByBucketKey($clientIp)) as $bucket) {
            $secondsLeft = max($secondsLeft, $this->limiter->availableIn($bucket));
        }

        return $secondsLeft;
    }

    public function maxPerMinute(): int
    {
        return $this->maxPerMinute;
    }

    /**
     * @return array<string, int> the limit of each bucket that applies to the client
     */
    private function limitsByBucketKey(?string $clientIp): array
    {
        $binary = $this->packedClientIp($clientIp);

        if ($binary === null) {
            return [self::UNRESOLVED_CLIENT_BUCKET_KEY => $this->maxPerMinute];
        }

        $limitsByBucketKey = [$this->bucketKeyFor($binary) => $this->maxPerMinute];

        if ($this->maxPerMinutePerIpv6Slash48 !== null && strlen($binary) === 16) {
            $limitsByBucketKey[$this->networkKey($binary, 6, 'v6-48')] = $this->maxPerMinutePerIpv6Slash48;
        }

        return $limitsByBucketKey;
    }

    /**
     * @internal Exposed for tests.
     */
    public function bucketKey(?string $clientIp): string
    {
        $binary = $this->packedClientIp($clientIp);

        return $binary === null ? self::UNRESOLVED_CLIENT_BUCKET_KEY : $this->bucketKeyFor($binary);
    }

    private function packedClientIp(?string $clientIp): ?string
    {
        return $clientIp === null ? null : $this->ipAllowlist->packed($clientIp);
    }

    /**
     * IPv4 by full address, IPv6 by /64.
     */
    private function bucketKeyFor(string $binary): string
    {
        return strlen($binary) === 4 ? $this->networkKey($binary, 4, 'v4') : $this->networkKey($binary, 8, 'v6');
    }

    /**
     * Keeps the first `$networkBytes` bytes of the address and zeroes the rest.
     */
    private function networkKey(string $binary, int $networkBytes, string $tier): string
    {
        $network = substr($binary, 0, $networkBytes).str_repeat("\0", strlen($binary) - $networkBytes);

        return 'api-keys:v1:failures:'.$tier.':'.inet_ntop($network);
    }
}
