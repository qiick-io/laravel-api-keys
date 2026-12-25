<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\BackingCacheStoresService;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Console\Commands\PruneExpiredQuotasCommand;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\Testing\FakeAttemptLimiter;

mutates(PruneExpiredQuotasCommand::class);
mutates(BackingCacheStoresService::class);

/*
 * Runs on the engine under test: SQLite, MySQL, MariaDB or PostgreSQL.
 */
beforeEach(function (): void {
    foreach (['cache', 'api_key_cache'] as $table) {
        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->string('key')->primary();
            $blueprint->mediumText('value');
            $blueprint->bigInteger('expiration')->index();
        });
    }

    config([
        'cache.stores.database' => ['driver' => 'database', 'connection' => 'api_keys_erasure', 'table' => 'cache'],
        'cache.stores.api_keys' => ['driver' => 'database', 'connection' => 'api_keys_erasure', 'table' => 'api_key_cache'],
        'cache.stores.chain' => ['driver' => 'failover', 'stores' => ['array', 'api_keys']],
        'api-keys.cache_store' => 'api_keys',
    ]);
    app('cache')->forgetDriver(['database', 'api_keys']);
    app()->forgetInstance(AttemptLimiterContract::class);
    $this->freezeSecond();
});

afterEach(function (): void {
    array_map(Schema::dropIfExists(...), ['cache', 'api_key_cache']);
});

/** Two rows per window: the counter and its deadline. */
function seedExpiredWindows(int $windows): void
{
    $rows = [];

    foreach (range(1, $windows) as $window) {
        foreach (['', ':timer'] as $suffix) {
            $rows[] = ['key' => 'api-keys:v1:failures:v4:'.$window.$suffix, 'value' => 'i:1;', 'expiration' => now()->getTimestamp()];
        }
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('api_key_cache')->insert($chunk);
    }
}

it('deletes every expired window in chunks and keeps the live windows and the sent warnings', function (int $expiredWindows): void {
    seedExpiredWindows($expiredWindows);
    Cache::store('database')->put('application', 'entry', 1);
    $limiter = app(AttemptLimiterContract::class);
    $limiter->hit('live', 1);
    Cache::store('api_keys')->forever('warning', 'sent');
    DB::enableQueryLog();

    $this->artisan('api-keys:prune-quotas')
        ->expectsOutput('Expired quota rows deleted: '.($expiredWindows * 2))
        ->assertSuccessful();

    $deletes = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'delete'));

    expect($deletes)->toHaveCount(intdiv($expiredWindows * 2, 1000) + 1)
        ->and(DB::table('api_key_cache')->count())->toBe(3)
        ->and($limiter->remaining('live', 3))->toBe(2)
        ->and(Cache::store('api_keys')->get('warning'))->toBe('sent')
        ->and(DB::table('cache')->count())->toBe(1);
})->with(['one chunk' => 3, 'exactly one full chunk' => 500, 'two chunks' => 501]);

it('counts the expired rows and deletes nothing in a dry run', function (): void {
    seedExpiredWindows(2);

    $this->artisan('api-keys:prune-quotas', ['--dry-run' => true])
        ->expectsOutput('Expired quota rows to delete: 4')
        ->assertSuccessful();

    expect(DB::table('api_key_cache')->count())->toBe(4);
});

it('keeps a window that a request reopens between the selection and the delete', function (): void {
    seedExpiredWindows(1);
    $isReopened = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$isReopened): void {
        if (! $isReopened && str_starts_with($query, 'delete')) {
            $isReopened = true;
            DB::table('api_key_cache')->where('key', 'api-keys:v1:failures:v4:1')->update(['expiration' => now()->addMinute()->getTimestamp()]);
        }
    });

    $this->artisan('api-keys:prune-quotas')->expectsOutput('Expired quota rows deleted: 1')->assertSuccessful();

    expect(DB::table('api_key_cache')->pluck('key')->all())->toBe(['api-keys:v1:failures:v4:1']);
});

it('prunes a database store behind a failover store', function (): void {
    seedExpiredWindows(1);
    config(['api-keys.cache_store' => 'chain']);

    $this->artisan('api-keys:prune-quotas')->expectsOutput('Expired quota rows deleted: 2')->assertSuccessful();
});

it('does nothing when the quotas are not in a database store', function (?string $store): void {
    seedExpiredWindows(1);
    config(['api-keys.cache_store' => $store]);

    if ($store === null) {
        app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);
    }

    $this->artisan('api-keys:prune-quotas')->expectsOutput('Expired quota rows deleted: 0')->assertSuccessful();

    expect(DB::table('api_key_cache')->count())->toBe(2);
})->with(['array store' => 'array', 'limiter bound by the application' => null]);

it('accepts a cache repository without a store name', function (): void {
    seedExpiredWindows(1);
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService(Cache::repository(Cache::store('api_keys')->getStore())));

    $this->artisan('api-keys:prune-quotas')->expectsOutput('Expired quota rows deleted: 2')->assertSuccessful();
});

it('accepts a cache repository that is not Laravel\'s own', function (): void {
    seedExpiredWindows(1);
    $repository = Mockery::mock(Repository::class);
    $repository->allows('getStore')->andReturn(Cache::store('api_keys')->getStore());
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService($repository));

    $this->artisan('api-keys:prune-quotas')->expectsOutput('Expired quota rows deleted: 2')->assertSuccessful();
});

it('names the quota store when its definition is unusable', function (): void {
    config(['cache.stores.hollow' => ['driver' => 'failover', 'stores' => []], 'api-keys.cache_store' => 'hollow']);

    expect(fn () => Artisan::call('api-keys:prune-quotas'))
        ->toThrow(RuntimeException::class, 'The hollow cache store has no backing stores.');
});

it('schedules the pruning hourly on one server unless the product turns it off', function (bool $isScheduled): void {
    config(['api-keys.quotas.schedule' => $isScheduled]);
    app()->forgetInstance(Schedule::class);

    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn (Event $event): bool => str_contains((string) $event->command, 'api-keys:prune-quotas'),
    ));

    expect($events)->toHaveCount($isScheduled ? 1 : 0);

    if ($isScheduled) {
        expect($events[0]->expression)->toBe('0 * * * *')
            ->and($events[0]->onOneServer)->toBeTrue()
            ->and($events[0]->withoutOverlapping)->toBeTrue();
    }
})->with([true, false]);

it('fails boot when the schedule switch is not true or false', function (): void {
    config(['api-keys.quotas.schedule' => 'daily']);

    expect(fn () => app()->getProvider(ApiKeysServiceProvider::class)->boot())
        ->toThrow(InvalidArgumentException::class, 'api-keys.quotas.schedule must be true or false.');
});
