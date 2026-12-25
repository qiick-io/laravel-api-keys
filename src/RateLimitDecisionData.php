<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Per-key rate limit bucket. A null `maxAttempts` leaves the bucket
 * unlimited. `bucketKey` MUST be derived from the record's public id (and
 * optionally IP) — never from request body / user input. An internal id can
 * return after a database restore, and the new key would inherit the counters.
 */
final readonly class RateLimitDecisionData
{
    /**
     * @internal The authenticator and eraser must name the same cache buckets.
     * `v1` versions the stored shape: a new shape takes a new segment, so old
     * code in a rolling deploy never reads it.
     */
    public const string API_KEY_BUCKET_PREFIX = 'api-keys:v1:key:';

    /** @internal The rolling daily window. */
    public const string DAY_BUCKET_SUFFIX = ':day';

    /** @internal The rolling monthly window. */
    public const string MONTH_BUCKET_SUFFIX = ':month';

    /** @internal Counts who recorded a key's first use, so one racing request reports it. */
    public const string FIRST_USE_BUCKET_SUFFIX = ':first-use';

    // Pest gives constant declarations no line coverage; ApiKeyAuthenticatorTest pins the windows.
    /** The per-minute window, and the default window of every attempt counter. */
    public const int MINUTE_WINDOW_SECONDS = 60; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** The rolling daily window: 24 hours. */
    public const int DAY_WINDOW_SECONDS = 86_400; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** The rolling monthly window: 30 days. */
    public const int MONTH_WINDOW_SECONDS = 2_592_000; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /**
     * @throws \InvalidArgumentException when the limit is non-positive or the window is shorter than one second
     */
    public function __construct(
        public string $bucketKey,
        public ?int $maxAttempts,
        public int $decaySeconds = self::MINUTE_WINDOW_SECONDS,
    ) {
        if ($maxAttempts !== null && $maxAttempts < 1) {
            throw new \InvalidArgumentException('RateLimitDecisionData maxAttempts must be null or at least 1.');
        }

        // A zero or negative window expires the counter at once and silently opens the limit.
        if ($decaySeconds < 1) {
            throw new \InvalidArgumentException('RateLimitDecisionData decaySeconds must be at least 1.');
        }
    }
}
