<?php

declare(strict_types=1);

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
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

it('retries a database deadlock while opening a window', function (): void {
    limiterCacheStore('database');
    $store = Mockery::mock(DatabaseStore::class, [DB::connection(), 'cache'])->makePartial();
    $store->shouldReceive('add')->with('bucket', 0, 60)->once()->ordered()
        ->andThrow(new PDOException('Deadlock found when trying to get lock', 40001));
    $store->shouldReceive('add')->with('bucket', 0, 60)->once()->ordered()->passthru();
    $limiter = new CacheAttemptLimiterService(new Repository($store));

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 1]);
});

it('recovers when a database deadlock exhausts the locked transaction retries', function (): void {
    $cache = Mockery::mock(Repository::class, [limiterCacheStore('database')->getStore()])->makePartial();
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->times(5)->ordered()
        ->andThrow(new QueryException('sqlite', 'cache lookup', [], new PDOException('Deadlock found when trying to get lock', 40001)));
    $cache->shouldReceive('many')->with(['bucket', 'bucket:timer'])->once()->ordered()->passthru();
    $limiter = new CacheAttemptLimiterService($cache);

    expect($limiter->charge('bucket', 60, 1))->toMatchArray(['count' => 1])
        ->and($cache->get('bucket'))->toBe(1);
});
