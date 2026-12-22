<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Lock;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\InteractsWithTime;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;

/** @api Fixed windows on the selected Laravel cache store. */
final class CacheAttemptLimiterService implements AttemptLimiterContract
{
    use InteractsWithTime;

    private const int DATABASE_ATTEMPTS = 5;

    private const array DATABASE_DEADLOCK_STATES = ['40001', '40P01'];

    private const int DATABASE_RETRY_MIN_MICROSECONDS = 1_000;

    private const int DATABASE_RETRY_MAX_MICROSECONDS = 20_000;

    private const int LOCK_LEASE_SECONDS = 30;

    private const int LOCK_WAIT_SECONDS = 5;

    private const int LOCK_POLL_MILLISECONDS = 5;

    /** Redis serialises a bucket's reads and writes in a single script, including TTL. */
    private const string REDIS_WINDOW = <<<'LUA'
        local key = KEYS[1]
        local decay = tonumber(ARGV[1])
        local maximum = tonumber(ARGV[2])
        local expectedDeadline = tonumber(ARGV[3])
        local ttl = redis.call('PTTL', key)
        local storedCount = tonumber(redis.call('GET', key)) or 0
        local count = math.max(0, storedCount)
        local opened = ttl < 0

        if opened then
            if decay <= 0 then return {0, 0, 0} end
            redis.call('SET', key, 1, 'EX', decay)
            ttl = decay * 1000
            count = 1
        end

        local deadline = redis.pcall('PEXPIRETIME', key)
        if type(deadline) == 'table' then
            local now = redis.call('TIME')
            deadline = (tonumber(now[1]) * 1000) + math.floor(tonumber(now[2]) / 1000) + ttl
        end

        if decay == -1 then
            if count > 0 and (expectedDeadline == 0 or deadline == expectedDeadline) then
                count = redis.call('DECR', key)
            end
        elseif decay > 0 and not opened then
            if count >= maximum then
                count = maximum + 1
            else
                count = redis.call('INCRBY', key, 1 + count - storedCount)
            end
        end

        return {count, deadline, math.max(1, math.ceil(ttl / 1000))}
        LUA;

    private RateLimiter $rateLimiter;

    public function __construct(private Repository $cache)
    {
        $this->rateLimiter = new RateLimiter($cache);
    }

    public function hit(string $key, int $decaySeconds = RateLimitDecisionData::MINUTE_WINDOW_SECONDS): int
    {
        return $this->charge($key, $decaySeconds, PHP_INT_MAX)['count'];
    }

    /**
     * @internal Reserve room without charging a request that the bucket refuses.
     *
     * @return array{count: int, deadline: int, retryAfter: int}
     */
    public function charge(string $key, int $decaySeconds, int $maxAttempts): array
    {
        if ($decaySeconds < 1) {
            throw new \InvalidArgumentException('An attempt window must last at least one second.');
        }

        $window = $this->window($key, $decaySeconds, $maxAttempts);

        if ($window['count'] < 1) {
            throw new \RuntimeException('The cache store did not count the attempt.');
        }

        return $window;
    }

    public function decrement(string $key): void
    {
        $this->refund($key, 0);
    }

    /** @internal A deferred refund applies only to the window that charged it. */
    public function refund(string $key, int $deadline): void
    {
        $this->window($key, -1, 0, $deadline);
    }

    public function availableIn(string $key): int
    {
        return $this->window($key, 0, 0)['retryAfter'];
    }

    public function remaining(string $key, int $maxAttempts): int
    {
        return max(0, $maxAttempts - $this->window($key, 0, 0)['count']);
    }

    /** @return array{count: int, deadline: int, retryAfter: int} */
    private function window(string $key, int $decay, int $maximum, int $expectedDeadline = 0): array
    {
        $key = $this->rateLimiter->cleanRateLimiterKey($key);
        $store = $this->cache->getStore();

        if ($store instanceof RedisStore) {
            $connection = $store->connection();
            $arguments = [$store->getPrefix().$key, $decay, $maximum, $expectedDeadline];
            $result = $connection instanceof PhpRedisConnection
                ? $connection->withoutSerializationOrCompression(fn (): mixed => $connection->eval(self::REDIS_WINDOW, 1, ...$arguments))
                : $connection->command('eval', [self::REDIS_WINDOW, 1, ...$arguments]);

            if (! is_array($result) || ! array_is_list($result) || count($result) !== 3
                || ! is_int($result[0]) || ! is_int($result[1]) || ! is_int($result[2])) {
                throw new \RuntimeException('The cache store did not return an attempt window.');
            }

            return ['count' => $result[0], 'deadline' => $result[1], 'retryAfter' => $result[2]];
        }

        $operation = fn (): array => $this->updateWindow($key, $decay, $maximum, $expectedDeadline);

        if ($decay === 0) {
            return $operation();
        }

        if ($store instanceof DatabaseStore) {
            $connection = $store->getConnection();

            for ($attempt = 0; $attempt < self::DATABASE_ATTEMPTS; $attempt++) {
                try {
                    if ($decay > 0) {
                        // Insert a lockable row; competing inserts share its unique key.
                        $connection->transaction(fn (): bool => $store->add($key, 0, $decay), self::DATABASE_ATTEMPTS);
                    }

                    $window = $connection->transaction(function () use ($store, $key, $operation): ?array {
                        // An expired row can disappear while SELECT FOR UPDATE is waiting.
                        // Only a successful increment holds the lock through this transaction.
                        return $store->increment($key, 0) === false ? null : $operation();
                    }, self::DATABASE_ATTEMPTS);
                } catch (QueryException $exception) {
                    if ($attempt === self::DATABASE_ATTEMPTS - 1 || ! in_array((string) $exception->getCode(), self::DATABASE_DEADLOCK_STATES, true)) {
                        throw $exception;
                    }

                    // Stagger workers that exhausted their transaction retries on the same expired row.
                    usleep(random_int(self::DATABASE_RETRY_MIN_MICROSECONDS, self::DATABASE_RETRY_MAX_MICROSECONDS) * ($attempt + 1));

                    continue;
                }

                if ($window !== null) {
                    return $window;
                }

                if ($decay < 0) {
                    // A refund cannot open a missing window.
                    return ['count' => 0, 'deadline' => 0, 'retryAfter' => 0];
                }
            }

            throw new \RuntimeException('The database cache store could not lock the attempt window.');
        }

        if (! $store instanceof LockProvider) {
            throw new \RuntimeException('The cache store cannot lock attempt windows.');
        }

        $lock = $store->lock($key.':window-lock', self::LOCK_LEASE_SECONDS);

        if ($lock instanceof Lock) {
            $lock->betweenBlockedAttemptsSleepFor(self::LOCK_POLL_MILLISECONDS);
        }

        $lock->block(self::LOCK_WAIT_SECONDS);

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /** @return array{count: int, deadline: int, retryAfter: int} */
    private function updateWindow(string $key, int $decay, int $maximum, int $expectedDeadline): array
    {
        $timer = $key.':timer';
        $values = $this->cache->many([$key, $timer]);
        $now = $this->currentTime();
        $deadline = is_numeric($values[$timer]) ? (int) $values[$timer] : 0;
        $retryAfter = max(0, $deadline - $now);
        $count = is_numeric($values[$key]) ? max(0, (int) $values[$key]) : 0;

        if ($retryAfter === 0 || $values[$key] === null) {
            if ($decay <= 0) {
                return ['count' => 0, 'deadline' => 0, 'retryAfter' => 0];
            }

            $deadline = $retryAfter > 0 ? $deadline : $now + $decay;
            $retryAfter = $deadline - $now;
            $count = $this->cache->putMany([$key => 1, $timer => $deadline], $retryAfter) ? 1 : 0;
        } elseif ($decay > 0) {
            if ($count >= $maximum) {
                $count = $maximum + 1;
            } else {
                $count = $this->cache->put($key, $count + 1, $retryAfter) ? $count + 1 : 0;
            }
        } elseif ($decay < 0 && $count > 0 && ($expectedDeadline === 0 || $deadline === $expectedDeadline)) {
            if (! $this->cache->put($key, --$count, $retryAfter)) {
                throw new \RuntimeException('The cache store did not refund the attempt.');
            }
        }

        return ['count' => $count, 'deadline' => $deadline, 'retryAfter' => $retryAfter];
    }
}
