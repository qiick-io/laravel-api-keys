<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\RateLimitDecisionData;

/**
 * @api Counter store behind the per-key rate limits and the pre-auth failed-attempt limiter.
 *
 * The package never asks "is there room?" and then counts in a second step:
 * concurrent requests would all see room and all get through. It counts first
 * with {@see hit()}, which must be one atomic increment in the shared store,
 * and compares the returned count with the limit. If a later quota refuses
 * the request, an earlier accepted attempt is handed back with {@see decrement()}.
 *
 * The package binds {@see CacheAttemptLimiterService} on `api-keys.cache_store`
 * and reserves only available quota in its fixed windows. Tests can use
 * the in-memory fake.
 */
interface AttemptLimiterContract
{
    /**
     * Atomically adds one attempt to `$key` and returns the bucket's count
     * including it. The first hit opens a window of `$decaySeconds`; later
     * hits must not extend it.
     */
    public function hit(string $key, int $decaySeconds = RateLimitDecisionData::MINUTE_WINDOW_SECONDS): int;

    /**
     * Atomically takes back one attempt previously added with {@see hit()}.
     * A missing counter (its window expired) stays missing, and a counter
     * never goes below zero.
     */
    public function decrement(string $key): void;

    public function availableIn(string $key): int;

    /** A zero or negative result means the bucket is exhausted. */
    public function remaining(string $key, int $maxAttempts): int;
}
