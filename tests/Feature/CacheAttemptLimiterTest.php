<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Lock;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Lock as CacheLockContract;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Tests\Support\RacedRefundCacheRepository;

mutates(CacheAttemptLimiterService::class);

/**
 * The same behaviour on every cache store Testbench can run in process: array,
 * file, and database (in-memory SQLite). Real Redis and Memcached run in
 * tests/Database/CacheAttemptLimiterStoreTest, and the cross-process races in
 * tests/Database/CacheAttemptLimiterConcurrencyTest.
 */
function limiterCacheStore(string $store): Repository
{
    config(['cache.stores.file.path' => sys_get_temp_dir().'/api-keys-limiter-test']);

    if ($store === 'database' && ! Schema::hasTable('cache')) {
        // Laravel's own cache table (its create_cache_table migration).
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });
    }

    $repository = Cache::store($store);
    $repository->flush();

    return $repository;
}

function cacheLimiter(string $store): CacheAttemptLimiterService
{
    return new CacheAttemptLimiterService(limiterCacheStore($store));
}

dataset('in-process stores', ['array', 'file', 'database']);

it('opens a 60-second window by default and reports nothing for an unknown bucket', function (string $store): void {
    $this->freezeTime();
    $limiter = cacheLimiter($store);

    expect($limiter->availableIn('unknown'))->toBe(0)
        ->and($limiter->remaining('unknown', 3))->toBe(3)
        ->and($limiter->hit('bucket'))->toBe(1)
        ->and($limiter->availableIn('bucket'))->toBe(60)
        ->and($limiter->hit('bucket'))->toBe(2)
        ->and($limiter->hit('bucket'))->toBe(3)
        ->and($limiter->remaining('bucket', 5))->toBe(2)
        ->and($limiter->remaining('bucket', 2))->toBe(0);
})->with('in-process stores');

it('keeps the window its first hit opened, then starts a new one once it expires', function (string $store): void {
    $this->freezeTime();
    $limiter = cacheLimiter($store);

    expect($limiter->hit('bucket', 60))->toBe(1);

    $this->travel(30)->seconds();

    expect($limiter->hit('bucket', 600))->toBe(2)
        ->and($limiter->availableIn('bucket'))->toBe(30);

    $this->travel(31)->seconds();

    expect($limiter->availableIn('bucket'))->toBe(0)
        ->and($limiter->remaining('bucket', 5))->toBe(5)
        ->and($limiter->hit('bucket', 10))->toBe(1)
        ->and($limiter->availableIn('bucket'))->toBe(10);
})->with('in-process stores');

it('keeps buckets apart', function (string $store): void {
    $limiter = cacheLimiter($store);

    $limiter->hit('first');
    $limiter->hit('first');

    expect($limiter->hit('second'))->toBe(1)
        ->and($limiter->remaining('first', 5))->toBe(3);
})->with('in-process stores');

it('takes back an attempt, never below zero', function (string $store): void {
    $limiter = cacheLimiter($store);

    $limiter->hit('bucket', 60);
    $limiter->hit('bucket', 60);
    $limiter->decrement('bucket');

    expect($limiter->remaining('bucket', 5))->toBe(4);

    $limiter->decrement('bucket');
    $limiter->decrement('bucket');

    expect($limiter->remaining('bucket', 5))->toBe(5)
        ->and($limiter->hit('bucket', 60))->toBe(1);
})->with('in-process stores');

it('never brings back a missing or expired counter, so a long window keeps its length', function (string $store): void {
    $this->freezeTime();
    $limiter = cacheLimiter($store);

    $limiter->decrement('missing');

    expect(Cache::store($store)->get('missing'))->toBeNull();

    $limiter->hit('day', 10);
    $this->travel(11)->seconds();
    $limiter->decrement('day');

    // A decrement on the expired counter would have opened a 60-second window at -1.
    expect($limiter->hit('day', 86_400))->toBe(1)
        ->and($limiter->availableIn('day'))->toBe(86_400);
})->with('in-process stores');

it('keeps counting after a refund races another worker below zero', function (string $store, string $race): void {
    $this->freezeTime();
    $limiter = new CacheAttemptLimiterService(new RacedRefundCacheRepository(limiterCacheStore($store), $race));

    $limiter->hit('bucket', 60);
    $limiter->decrement('bucket');

    // Left at -1, the next hit would count 0 and fail closed for good.
    expect($limiter->hit('bucket', 60))->toBe(1)
        ->and($limiter->hit('bucket', 60))->toBe(2)
        ->and($limiter->availableIn('bucket'))->toBe(60);
})->with([
    'array, expired' => ['array', 'expired'],
    'array, concurrent' => ['array', 'concurrent'],
    'file, expired' => ['file', 'expired'],
    'file, concurrent' => ['file', 'concurrent'],
    'database, concurrent' => ['database', 'concurrent'],
]);

it('refuses a window shorter than one second', function (int $decaySeconds): void {
    expect(fn () => cacheLimiter('array')->hit('bucket', $decaySeconds))
        ->toThrow(InvalidArgumentException::class, 'An attempt window must last at least one second.');
})->with([0, -1]);

it('accepts a one-second window', function (): void {
    $this->freezeTime();
    $limiter = cacheLimiter('array');

    expect($limiter->hit('bucket', 1))->toBe(1)
        ->and($limiter->availableIn('bucket'))->toBe(1);
});

it('fails closed when the store does not count the attempt', function (): void {
    config(['cache.stores.none' => ['driver' => 'null']]);
    $limiter = new CacheAttemptLimiterService(Cache::store('none'));

    expect(fn () => $limiter->hit('bucket'))
        ->toThrow(RuntimeException::class, 'The cache store did not count the attempt.');
});

it('is the AttemptLimiterContract the package binds by default', function (): void {
    config(['cache.default' => 'array']);

    expect(app(AttemptLimiterContract::class))->toBeInstanceOf(CacheAttemptLimiterService::class);
});

it('keeps the original deadline when a fully refunded bucket is charged again', function (string $store): void {
    $this->freezeTime();
    $limiter = cacheLimiter($store);
    $limiter->hit('bucket', 60);
    $this->travel(20)->seconds();
    $limiter->decrement('bucket');

    expect($limiter->hit('bucket', 3600))->toBe(1)
        ->and($limiter->availableIn('bucket'))->toBe(40);

    $this->travel(41)->seconds();

    expect($limiter->hit('bucket', 3600))->toBe(1)
        ->and($limiter->availableIn('bucket'))->toBe(3600);
})->with('in-process stores');

it('does not apply an old reservation refund to a new window', function (string $store): void {
    $this->freezeTime();
    $limiter = cacheLimiter($store);
    $oldWindow = $limiter->charge('bucket', 2, 1);
    $this->travel(3)->seconds();
    $limiter->charge('bucket', 60, 1);
    $limiter->refund('bucket', $oldWindow['deadline']);

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 2, 'retryAfter' => 60]);
})->with('in-process stores');

it('retries a charge when the database window row cannot be locked', function (): void {
    limiterCacheStore('database');
    $store = Mockery::mock(DatabaseStore::class, [DB::connection(), 'cache'])->makePartial();
    $store->shouldReceive('increment')->with('bucket', 0)->once()->ordered()->andReturnFalse();
    $store->shouldReceive('increment')->with('bucket', 0)->once()->ordered()->passthru();
    $limiter = new CacheAttemptLimiterService(new Repository($store));

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 1]);
});

it('rejects malformed database attempt windows', function (mixed $window): void {
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->expects('transaction')->with(Mockery::type(Closure::class), 5)->andReturn($window);
    $store = Mockery::mock(DatabaseStore::class);
    $store->expects('getConnection')->andReturn($connection);
    $limiter = new CacheAttemptLimiterService(new Repository($store));

    expect(fn () => $limiter->decrement('bucket'))
        ->toThrow(RuntimeException::class, 'The cache store did not return an attempt window.');
})->with([
    'non-array' => [false],
    'missing count' => [['deadline' => 1_900_000_000, 'retryAfter' => 60]],
    'invalid count' => [['count' => '1', 'deadline' => 1_900_000_000, 'retryAfter' => 60]],
    'invalid deadline' => [['count' => 1, 'deadline' => '1900000000', 'retryAfter' => 60]],
    'invalid remaining time' => [['count' => 1, 'deadline' => 1_900_000_000, 'retryAfter' => '60']],
]);

it('retries a database deadlock while opening a window', function (): void {
    limiterCacheStore('database');
    $store = Mockery::mock(DatabaseStore::class, [DB::connection(), 'cache'])->makePartial();
    $store->shouldReceive('add')->with('bucket', 0, 60)->once()->ordered()
        ->andThrow(new PDOException('Deadlock found when trying to get lock', 40001));
    $store->shouldReceive('add')->with('bucket', 0, 60)->once()->ordered()->passthru();
    $limiter = new CacheAttemptLimiterService(new Repository($store));

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 1]);
});

it('recovers when a database deadlock exhausts the locked transaction retries', function (string $sqlState): void {
    $cache = Mockery::mock(Repository::class, [limiterCacheStore('database')->getStore()])->makePartial();
    $failure = new class($sqlState) extends PDOException
    {
        public function __construct(string $sqlState)
        {
            parent::__construct('deadlock detected');
            $this->code = $sqlState;
        }
    };
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->times(5)->ordered()
        ->andThrow(new QueryException('sqlite', 'cache lookup', [], $failure));
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->once()->ordered()->passthru();
    $limiter = new CacheAttemptLimiterService($cache);

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 1])
        ->and($cache->get('bucket'))->toBe(1);
})->with(['40001', '40P01']);

it('gives up after five missing database row locks', function (): void {
    limiterCacheStore('database');
    $store = Mockery::mock(DatabaseStore::class, [DB::connection(), 'cache'])->makePartial();
    $store->shouldReceive('increment')->with('bucket', 0)->times(5)->ordered()->andReturnFalse();
    $store->shouldReceive('increment')->with('bucket', 0)->ordered()->passthru();

    expect(fn () => (new CacheAttemptLimiterService(new Repository($store)))->charge('bucket', 60, 1))
        ->toThrow(RuntimeException::class, 'The database cache store could not lock the attempt window.');
});

it('propagates the final database failure without starting another retry', function (bool $isDeadlock, int $attempts): void {
    $cache = Mockery::mock(Repository::class, [limiterCacheStore('database')->getStore()])->makePartial();
    $failure = new QueryException('sqlite', 'cache lookup', [], new PDOException(
        $isDeadlock ? 'deadlock detected' : 'query rejected',
        $isDeadlock ? 40001 : 42000,
    ));
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->times($attempts)->ordered()->andThrow($failure);
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->ordered()->passthru();

    expect(fn () => (new CacheAttemptLimiterService($cache))->charge('bucket', 60, 1))
        ->toThrow(fn (QueryException $exception) => expect($exception)->toBe($failure));
})->with([
    'persistent deadlock' => [true, 25],
    'other database error' => [false, 1],
]);

it('pins the database backoff range excluded from declaration coverage', function (): void {
    expect((new ReflectionClass(CacheAttemptLimiterService::class))->getConstants())->toMatchArray([
        'DATABASE_RETRY_MIN_MICROSECONDS' => 1_000,
        'DATABASE_RETRY_MAX_MICROSECONDS' => 20_000,
    ]);
});

it('opens and counts a one-second window on a database store', function (): void {
    $this->freezeTime();
    $limiter = cacheLimiter('database');

    expect($limiter->hit('bucket', 1))->toBe(1)
        ->and($limiter->hit('bucket', 1))->toBe(2);
});

it('keeps the existing deadline when a cache entry needs rebuilding with one second left', function (): void {
    $this->freezeTime();
    $cache = limiterCacheStore('array');
    $limiter = new CacheAttemptLimiterService($cache);
    $deadline = now()->timestamp + 1;
    $cache->put('bucket:timer', $deadline, 1);

    expect($limiter->charge('bucket', 60, 3))
        ->toBe(['count' => 1, 'deadline' => $deadline, 'retryAfter' => 1]);
});

it('normalises numeric cache values and refuses without incrementing a full bucket', function (): void {
    $this->freezeTime();
    $cache = limiterCacheStore('array');
    $limiter = new CacheAttemptLimiterService($cache);
    $deadline = now()->timestamp + 60;
    $cache->put('bucket:timer', (string) $deadline, 60);
    $cache->put('bucket', '1.5', 60);

    expect($limiter->charge('bucket', 60, 2))
        ->toBe(['count' => 2, 'deadline' => $deadline, 'retryAfter' => 60])
        ->and($limiter->charge('bucket', 60, 2))
        ->toBe(['count' => 3, 'deadline' => $deadline, 'retryAfter' => 60])
        ->and($cache->get('bucket'))->toBe(2);
});

it('normalises legacy negative and invalid counters and leaves zero untouched on refunds', function (mixed $counter): void {
    $this->freezeTime();
    $cache = limiterCacheStore('array');
    $limiter = new CacheAttemptLimiterService($cache);
    $cache->put('bucket:timer', now()->timestamp + 60, 60);
    $cache->put('bucket', $counter, 60);

    expect($limiter->remaining('bucket', 3))->toBe(3)
        ->and($limiter->hit('bucket'))->toBe(1);
    $limiter->decrement('bucket');
    $limiter->decrement('bucket');

    expect($cache->get('bucket'))->toBe(0);
})->with([-1, 'invalid']);

it('refuses a charge when a live counter cannot be written', function (): void {
    $cache = Mockery::mock(Repository::class, [new ArrayStore])->makePartial();
    $limiter = new CacheAttemptLimiterService($cache);
    $limiter->hit('bucket');
    $cache->expects('put')->with('bucket', 2, Mockery::type('int'))->andReturnFalse();

    expect(fn () => $limiter->hit('bucket'))
        ->toThrow(RuntimeException::class, 'The cache store did not count the attempt.');
});

it('uses a bucket-specific cache lock and releases it after charging', function (bool $isLaravelLock): void {
    $store = Mockery::mock(ArrayStore::class)->makePartial();
    $lock = Mockery::mock($isLaravelLock ? Lock::class : CacheLockContract::class);
    $store->expects('lock')->with('bucket:window-lock', 30)->andReturn($lock);

    if ($isLaravelLock) {
        $lock->expects('betweenBlockedAttemptsSleepFor')->with(5)->andReturnSelf();
    }

    $lock->expects('block')->with(5)->andReturnTrue();
    $lock->expects('release')->andReturnTrue();

    expect((new CacheAttemptLimiterService(new Repository($store)))->hit('bucket'))->toBe(1);
})->with([true, false]);

it('rejects a cache store that cannot coordinate writes', function (): void {
    $limiter = new CacheAttemptLimiterService(new Repository(Mockery::mock(Store::class)));

    expect(fn () => $limiter->hit('bucket'))
        ->toThrow(RuntimeException::class, 'The cache store cannot lock attempt windows.');
});

/** Provides script replies from the Redis command client without a live connection. */
function limiterWithRedisReply(mixed $reply): CacheAttemptLimiterService
{
    $connection = Mockery::mock(RedisConnection::class);
    $connection->expects('command')->with('eval', Mockery::on(
        fn (array $arguments): bool => is_string($arguments[0]) && array_slice($arguments, 1) === [1, 'prefix:bucket', 60, 5, 0],
    ))->andReturn($reply);
    $store = Mockery::mock(RedisStore::class);
    $store->expects('connection')->andReturn($connection);
    $store->expects('getPrefix')->andReturn('prefix:');

    return new CacheAttemptLimiterService(new Repository($store));
}

it('passes the prefixed key and window limits to the Redis command client', function (): void {
    expect(limiterWithRedisReply([2, 1_900_000_000_000, 17])->charge('bucket', 60, 5))
        ->toBe(['count' => 2, 'deadline' => 1_900_000_000_000, 'retryAfter' => 17]);
});

it('rejects malformed Redis window replies', function (mixed $reply): void {
    expect(fn () => limiterWithRedisReply($reply)->charge('bucket', 60, 5))
        ->toThrow(RuntimeException::class, 'The cache store did not return an attempt window.');
})->with([
    'non-array' => [false],
    'non-list' => [[2 => 17, 0 => 2, 1 => 1_900_000_000_000]],
    'wrong length' => [[2, 1_900_000_000_000, 17, 0]],
    'invalid count' => [['2', 1_900_000_000_000, 17]],
    'invalid deadline' => [[2, '1900000000000', 17]],
    'invalid remaining time' => [[2, 1_900_000_000_000, '17']],
]);
