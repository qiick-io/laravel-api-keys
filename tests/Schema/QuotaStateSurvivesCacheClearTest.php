<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\RateLimitDecisionData;

/*
 * The README recipe on the engine under test (SQLite, MySQL, MariaDB, PostgreSQL):
 * a dedicated cache table keeps the quotas and the sent warnings across cache:clear.
 */
beforeEach(function (): void {
    foreach (['cache', 'api_key_cache'] as $table) {
        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->string('key')->primary();
            $blueprint->mediumText('value');
            $blueprint->bigInteger('expiration')->index();
        });
    }

    Schema::create('cache_locks', function (Blueprint $blueprint): void {
        $blueprint->string('key')->primary();
        $blueprint->string('owner');
        $blueprint->bigInteger('expiration')->index();
    });

    config([
        'cache.default' => 'database',
        'cache.stores.database' => ['driver' => 'database', 'connection' => 'api_keys_erasure', 'table' => 'cache'],
        'cache.stores.api_keys' => ['driver' => 'database', 'connection' => 'api_keys_erasure', 'table' => 'api_key_cache'],
        'api-keys.cache_store' => 'api_keys',
    ]);
    app('cache')->forgetDriver(['database', 'api_keys']);
    app()->forgetInstance(AttemptLimiterContract::class);
});

afterEach(function (): void {
    array_map(Schema::dropIfExists(...), ['cache', 'api_key_cache', 'cache_locks']);
});

it('keeps the day and month quotas and the sent legacy warnings when the application cache is cleared', function (): void {
    $limiter = app(AttemptLimiterContract::class);
    assert($limiter instanceof CacheAttemptLimiterService);
    $limiter->charge('api-keys:v1:key:42:day', RateLimitDecisionData::DAY_WINDOW_SECONDS, 3);
    $month = $limiter->charge('api-keys:v1:key:42:month', RateLimitDecisionData::MONTH_WINDOW_SECONDS, 3);
    $gate = app(LegacyFormatWarningGateContract::class);
    $gate->markSent('warning', (string) $gate->claim('warning', 900));
    Cache::put('application', 'entry');

    $this->artisan('cache:clear')->assertSuccessful();

    expect(Cache::has('application'))->toBeFalse()
        ->and($limiter->remaining('api-keys:v1:key:42:day', 3))->toBe(2)
        ->and($limiter->charge('api-keys:v1:key:42:month', RateLimitDecisionData::MONTH_WINDOW_SECONDS, 3))
        ->toMatchArray(['count' => 2, 'deadline' => $month['deadline']])
        ->and($gate->claim('warning', 900))->toBeNull();
});

it('fails api-keys:check in production until the quotas leave the default cache table', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config(['api-keys.product_prefix' => 'tst']);

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('would reset')
        ->expectsOutputToContain('Legacy-format warning gate: claims on the api_keys cache store.');

    config(['api-keys.cache_store' => null]);
    app()->forgetInstance(AttemptLimiterContract::class);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('cache:clear and optimize:clear would reset the quotas and failed-attempt lockouts: the database cache store shares its storage with the default cache store.')
        ->assertExitCode(1);
});
