<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Repository as CacheRepositoryContract;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\ConfigLifetimePolicy;
use Qiick\ApiKeys\Console\Commands\CheckApiKeysCommand;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Contracts\LifetimePolicyContract;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\Testing\FakeAttemptLimiter;
use Qiick\ApiKeys\Testing\FakeLegacyFormatWarningGate;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\Tests\Support\ReferenceApiKeysSchema;
use Qiick\ApiKeys\Tests\Support\RegexLegacyTokenMatcher;
use Qiick\ApiKeys\TokenCodecService;

mutates(ApiKeysServiceProvider::class);
mutates(CheckApiKeysCommand::class);

enum QuotaCacheStoreEnum: string
{
    case File = 'file';
}

enum NumberedQuotaCacheStoreEnum: int
{
    case File = 1;
}

beforeEach(function (): void {
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
    });
    Schema::create('principals', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });
    Schema::create('api_keys', static function (Blueprint $table): void {
        ReferenceApiKeysSchema::define($table, 'sqlite');
        $table->foreign('owner_principal_id')->references('id')->on('principals')->restrictOnDelete();
    });
});

it('merges the package defaults into the api-keys config', function (): void {
    expect(config('api-keys'))->toMatchArray([
        'product_prefix' => 'tst',
        'environment' => null,
        'rotation_grace_hours' => 24,
        'rotation_max_grace_hours' => 168,
        'usage_throttle_seconds' => 60,
        'usage_bypass_throttle_on_ip_change' => true,
        'default_rate_limit_per_minute' => 60,
        'failed_attempts_per_minute' => 20,
        'resource_metadata_url' => null,
        'cache_store' => null,
        'legacy_matchers' => [],
    ]);

    expect(config('api-keys.legacy.accept_until'))->toBeNull();
});

it('guards the Testbench application against unfaked HTTP requests and processes', function (): void {
    expect(Http::preventingStrayRequests())->toBeTrue()
        ->and(Process::preventingStrayProcesses())->toBeTrue()
        ->and(Process::isRecording())->toBeTrue();
});

it('binds RotationService with config rotation_max_grace_hours', function (): void {
    config(['api-keys.rotation_max_grace_hours' => 48]);

    $service = app(RotationService::class);

    expect($service)->toBeInstanceOf(RotationService::class)
        ->and($service->maxGraceHours())->toBe(48)
        ->and(app(RotationService::class))->toBe($service);
});

it('lets an app publish the config file', function (): void {
    // A directory of its own: a file left in the shared Testbench app would break every later test process.
    $configPath = sys_get_temp_dir().'/api-keys-config-'.bin2hex(random_bytes(4));
    $published = $configPath.'/api-keys.php';
    app()->useConfigPath($configPath);
    app()->register(ApiKeysServiceProvider::class, force: true);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'api-keys-config', '--force' => true])
            ->assertSuccessful()->run();

        expect($published)->toBeFile()
            ->and(file_get_contents($published))->toBe(file_get_contents(dirname(__DIR__, 2).'/config/api-keys.php'));
    } finally {
        File::deleteDirectory($configPath);
    }
});

it('fails boot when legacy_matchers is set without API_KEYS_LEGACY_ACCEPT_UNTIL', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => null,
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'API_KEYS_LEGACY_ACCEPT_UNTIL');
});

it('fails boot when API_KEYS_LEGACY_ACCEPT_UNTIL is not an absolute ISO-8601 timestamp', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => 'not-a-date',
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'DATE_ATOM');
});

it('rejects relative accept_until strings at boot', function (string $relative): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => $relative,
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'DATE_ATOM');
})->with([
    'now',
    'tomorrow',
    '+10 years',
]);

it('rejects date-only accept_until values at boot', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01',
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'DATE_ATOM');
});

it('fails at application start for an invalid accept_until without resolving TokenCodecService', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00',
    ]);

    app()->forgetInstance(TokenCodecService::class);
    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(RuntimeException::class, 'DATE_ATOM');
});

it('accepts the UTC Z form in api-keys.legacy.accept_until at boot', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())->not->toThrow(RuntimeException::class);

    config([
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
    ]);

    app()->forgetInstance(TokenCodecService::class);
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle(
        new DateTimeImmutable('2027-01-01T00:00:00Z'),
    ));

    expect(fn () => $provider->boot())->not->toThrow(RuntimeException::class)
        ->and(app(TokenCodecService::class))->toBeInstanceOf(TokenCodecService::class);
});

it('boots when accept_until is an absolute DATE_ATOM timestamp', function (): void {
    config([
        'api-keys.product_prefix' => 'tst',
        'api-keys.legacy_matchers' => [],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00+00:00',
    ]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    // Empty matchers: codec boots without requiring accept_until.
    expect(fn () => $provider->boot())->not->toThrow(RuntimeException::class);
    app()->forgetInstance(TokenCodecService::class);
    expect(app(TokenCodecService::class))->toBeInstanceOf(TokenCodecService::class);

    config([
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00+00:00',
    ]);
    app()->forgetInstance(TokenCodecService::class);

    // RegexLegacyTokenMatcher needs acceptUntil via container — bind a fixture.
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle(
        new DateTimeImmutable('2027-01-01T00:00:00+00:00'),
    ));

    expect(fn () => $provider->boot())->not->toThrow(RuntimeException::class)
        ->and(app(TokenCodecService::class))->toBeInstanceOf(TokenCodecService::class);
});

it('enforces api-keys.max_lifetime_days on rotation without a product binding', function (): void {
    config(['api-keys.max_lifetime_days' => '30']);
    app()->forgetInstance(RotationService::class);

    $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $codec = app(TokenCodecService::class);
    $issued = $codec->issue();
    $record = (new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withExpiresAt($now->modify('+365 days'));

    expect(app(LifetimePolicyContract::class))->toBeInstanceOf(ConfigLifetimePolicy::class)
        ->and(fn () => app(RotationService::class)->rotate($record, $codec, new FixedClock($now), 0))
        ->toThrow(InvalidArgumentException::class, 'lifetime policy');
});

it('keeps a product LifetimePolicyContract binding over the config default', function (): void {
    config(['api-keys.max_lifetime_days' => '30']);
    $productPolicy = new ConfigLifetimePolicy(null);
    app()->instance(LifetimePolicyContract::class, $productPolicy);
    app()->forgetInstance(RotationService::class);

    $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $codec = app(TokenCodecService::class);
    $issued = $codec->issue();
    $record = (new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withExpiresAt($now->modify('+365 days'));

    $rotation = app(RotationService::class)->rotate($record, $codec, new FixedClock($now), 0);

    expect(app(LifetimePolicyContract::class))->toBe($productPolicy)
        ->and($rotation->lastRotatedAt)->toEqual($now);
});

it('fails boot when api-keys.max_lifetime_days is not a whole number of days >= 1', function (mixed $configured): void {
    config(['api-keys.max_lifetime_days' => $configured]);

    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())
        ->toThrow(InvalidArgumentException::class, 'API_KEYS_MAX_LIFETIME_DAYS');
})->with([
    'trailing garbage' => '30abc',
    'not a number' => 'thirty',
    'zero' => '0',
    'negative' => -5,
    'fraction' => '1.5',
    'leading space' => ' 30',
    'explicit plus sign' => '+30',
    'leading zero' => '030',
]);

it('boots with max_lifetime_days unset and allows any expiry', function (mixed $unset): void {
    config(['api-keys.max_lifetime_days' => $unset]);

    app()->getProvider(ApiKeysServiceProvider::class)->boot();

    expect(app(LifetimePolicyContract::class)->allowsExpiry(null, new DateTimeImmutable))->toBeTrue();
})->with(['null' => [null], 'empty' => ['']]);

it('fails boot when a brake or lease setting is not a whole number', function (string $key, mixed $configured): void {
    config([$key => $configured]);

    expect(fn () => app()->getProvider(ApiKeysServiceProvider::class)->boot())
        ->toThrow(InvalidArgumentException::class, $key);
})->with([
    'brake typo' => ['api-keys.failed_attempts_per_minute', 'twenty'],
    'brake trailing garbage' => ['api-keys.failed_attempts_per_minute', '20abc'],
    'brake negative' => ['api-keys.failed_attempts_per_minute', '-1'],
    'brake negative integer' => ['api-keys.failed_attempts_per_minute', -1],
    'brake padded' => ['api-keys.failed_attempts_per_minute', ' 20'],
    'brake empty' => ['api-keys.failed_attempts_per_minute', ''],
    'lease zero' => ['api-keys.expiry.claim_lease_seconds', '0'],
    'lease typo' => ['api-keys.expiry.claim_lease_seconds', '15min'],
    'warning window negative' => ['api-keys.legacy.warn_days_before', '-1'],
    'warning window negative integer' => ['api-keys.legacy.warn_days_before', -1],
    'warning window typo' => ['api-keys.legacy.warn_days_before', 'ninety'],
]);

it('boots with digit-only brake, lease and warning settings at their smallest values', function (): void {
    config([
        'api-keys.failed_attempts_per_minute' => '1',
        'api-keys.expiry.claim_lease_seconds' => '1',
        'api-keys.legacy.warn_days_before' => '0',
        'api-keys.max_lifetime_days' => '1',
    ]);

    app()->getProvider(ApiKeysServiceProvider::class)->boot();

    expect(app()->getProvider(ApiKeysServiceProvider::class)->wholeNumberSetting('api-keys.expiry.claim_lease_seconds', 1))->toBe(1);
});

/**
 * Points the default cache store at `$store` and drops anything resolved from the old one.
 */
function useDefaultCacheStore(string $store): void
{
    config(['cache.default' => $store]);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(AttemptLimiterContract::class);
}

it('counts attempts with Laravel\'s RateLimiter on the default cache store, or on api-keys.cache_store', function (): void {
    useDefaultCacheStore('array');
    $limiter = app(AttemptLimiterContract::class);
    $limiter->hit('bucket');

    expect($limiter)->toBeInstanceOf(CacheAttemptLimiterService::class)
        ->and(Cache::store('array')->get('bucket'))->toBe(1);

    config(['api-keys.cache_store' => 'file', 'cache.stores.file.path' => sys_get_temp_dir().'/api-keys-cache-store-test']);
    app()->forgetInstance(AttemptLimiterContract::class);
    Cache::store('file')->flush();
    app(AttemptLimiterContract::class)->hit('bucket');
    app(AttemptLimiterContract::class)->hit('bucket');

    expect(Cache::store('file')->get('bucket'))->toBe(2)
        ->and(Cache::store('array')->get('bucket'))->toBe(1);
});

it('fails at boot on an api-keys.cache_store that is not a store name', function (mixed $value): void {
    config(['api-keys.cache_store' => $value]);

    expect(fn () => app()->getProvider(ApiKeysServiceProvider::class)->boot())
        ->toThrow(InvalidArgumentException::class, 'api-keys.cache_store must be a cache store name, or null for the default store.');

    useDefaultCacheStore('array');

    expect(fn () => app(AttemptLimiterContract::class))
        ->toThrow(InvalidArgumentException::class, 'api-keys.cache_store must be a cache store name, or null for the default store.');
})->with(['', 0, false]);

it('fails api-keys:check on the null cache store, which would switch the limits off', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    useDefaultCacheStore('null');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The null cache store keeps no attempt counters')
        ->assertExitCode(1);
});

it('fails api-keys:check when the attempt store has no locks', function (): void {
    Cache::extend('unlocked', fn () => Cache::repository(Mockery::mock(Store::class)));
    config(['cache.stores.unlocked' => ['driver' => 'unlocked']]);
    useDefaultCacheStore('unlocked');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The unnamed cache store cannot lock attempt windows')
        ->assertFailed();
});

it('warns from api-keys:check on the file cache store, which is not atomic across workers', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    useDefaultCacheStore('array');
    config(['cache.stores.file.path' => sys_get_temp_dir().'/api-keys-cache-store-test', 'api-keys.cache_store' => 'file']);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The file cache store only coordinates workers sharing its filesystem.')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the file cache store.')
        ->expectsOutputToContain('API keys configuration is ready')
        ->assertSuccessful();
});

it('allows the array quota store in tests and warns in other non-production environments', function (string $environment): void {
    useDefaultCacheStore('array');

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('array cache store keeps')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the array cache store.')
        ->assertSuccessful();

    app()->detectEnvironment(fn (): string => $environment);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The array cache store keeps attempt counters per process')
        ->assertSuccessful();
})->with(['staging', 'prod']);

it('fails api-keys:check when the production quota store uses the array driver', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    useDefaultCacheStore('array');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Set api-keys.cache_store to a shared store.')
        ->assertExitCode(1);
});

it('fails api-keys:check when a production quota failover uses an unsuitable backing store', function (string $driver, string $problem, string $fallback): void {
    app()->detectEnvironment(fn (): string => 'production');
    config([
        'cache.stores.quota-failover' => ['driver' => 'failover', 'stores' => ['database', $fallback]],
        'cache.stores.nested-failover' => ['driver' => 'failover', 'stores' => ['database', 'quota-fallback']],
        'cache.stores.quota-fallback' => ['driver' => $driver],
        'api-keys.cache_store' => 'quota-failover',
    ]);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain($problem)
        ->assertExitCode(1);
})->with([
    'array' => ['array', 'The array cache store keeps attempt counters per process'],
    'null' => ['null', 'The null cache store keeps no attempt counters'],
])->with([
    'direct fallback' => 'quota-fallback',
    'nested fallback' => 'nested-failover',
]);

it('warns from api-keys:check about a file store in a nested quota failover', function (UnitEnum $backingStore): void {
    app()->detectEnvironment(fn (): string => 'production');
    $fileStore = ['driver' => 'file', 'path' => sys_get_temp_dir().'/api-keys-cache-store-test'];
    config([
        'cache.stores.file' => $fileStore,
        'cache.stores.1' => $fileStore,
        'cache.stores.quota-failover' => ['driver' => 'failover', 'stores' => ['database', 'nested-failover']],
        'cache.stores.nested-failover' => ['driver' => 'failover', 'stores' => [$backingStore]],
        'api-keys.cache_store' => 'quota-failover',
    ]);
    useDefaultCacheStore('array');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The file cache store only coordinates workers sharing its filesystem.')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the quota-failover cache store.')
        ->assertSuccessful();
})->with([QuotaCacheStoreEnum::File, NumberedQuotaCacheStoreEnum::File]);

it('fails api-keys:check on an invalid quota failover chain', function (array $stores, string $problem): void {
    config(['cache.stores.quota-failover' => ['driver' => 'failover', 'stores' => $stores]]);
    useDefaultCacheStore('quota-failover');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain($problem)
        ->assertExitCode(1);
})->with([
    'cycle' => [['quota-failover'], 'The quota cache stores form a cycle'],
    'empty' => [[], 'The quota-failover cache store has no backing stores'],
    'null member' => [[null], 'The quota-failover cache store must list named backing stores'],
]);

it('fails api-keys:check when an application binds the cache limiter to array despite the Redis configuration', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config(['api-keys.cache_store' => 'redis']);
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService(Cache::store('array')));

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The array cache store keeps attempt counters per process')
        ->assertExitCode(1);
});

it('accepts a cache limiter bound to Redis when the default store is array', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    useDefaultCacheStore('array');
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService(Cache::store('redis')));

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the redis cache store.')
        ->doesntExpectOutputToContain('only coordinates workers sharing its filesystem')
        ->assertSuccessful();
});

it('checks an application cache repository that has no Laravel store name', function (): void {
    $repository = Mockery::mock(CacheRepositoryContract::class);
    $repository->expects('getStore')->andReturn(Cache::store('redis')->getStore());
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService($repository));

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the unnamed cache store.')
        ->assertSuccessful();
});

it('fails api-keys:check when a memoized production quota store wraps an unsuitable store', function (string $store, string $problem): void {
    app()->detectEnvironment(fn (): string => 'production');
    Cache::extend('memoized-quota', fn () => Cache::memo($store));
    config(['cache.stores.memoized-quota' => ['driver' => 'memoized-quota']]);
    useDefaultCacheStore('memoized-quota');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain($problem)
        ->assertExitCode(1);
})->with([
    'array' => ['array', 'The array cache store keeps attempt counters per process'],
    'null' => ['null', 'The null cache store keeps no attempt counters'],
]);

it('accepts a memoized Redis quota store in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService(Cache::memo('redis')));

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('API keys configuration is ready.')
        ->assertSuccessful();
});

it('warns from api-keys:check on an in-memory SQLite quota store', function (): void {
    config([
        'database.connections.quota' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'cache.stores.database.connection' => 'quota',
    ]);
    useDefaultCacheStore('database');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The in-memory SQLite cache store keeps attempt counters per connection')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the database cache store.')
        ->assertSuccessful();
});

it('names an attempt limiter the application bound in api-keys:check', function (): void {
    app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('Attempt limiter: '.FakeAttemptLimiter::class.' (bound by the application).')
        ->assertSuccessful();
});

it('passes api-keys:check when the limiter and the settings are usable', function (): void {
    useDefaultCacheStore('array');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('API keys configuration is ready')
        ->assertSuccessful();
});

it('reports an invalid setting from api-keys:check', function (): void {
    useDefaultCacheStore('array');
    config(['api-keys.failed_attempts_per_minute' => 'twenty']);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('API_KEYS_FAILED_ATTEMPTS_PER_MINUTE')
        ->assertFailed();
});

it('fails api-keys:check when the application timezone is not UTC', function (): void {
    useDefaultCacheStore('array');
    config(['app.timezone' => 'Europe/Rome']);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('app.timezone must be UTC')
        ->assertFailed();
});

it('reports an unusable codec setting from api-keys:check', function (string $key, mixed $value, string $message): void {
    useDefaultCacheStore('array');
    config([$key => $value]);
    app()->forgetInstance(TokenCodecService::class);
    app()->forgetInstance(EnvironmentResolverContract::class);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'empty product prefix' => ['api-keys.product_prefix', '', 'api-keys.product_prefix must be set'],
    'unknown token version' => ['api-keys.token_version', 3, 'api-keys.token_version must be 1 or 2.'],
    'unknown environment' => ['api-keys.environment', 'foo', 'api-keys.environment must be "live" or "test" when set.'],
]);

it('builds the failed-attempt brake from api-keys.failed_attempts_per_minute', function (mixed $configured, int $blockedAfter): void {
    config(['api-keys.failed_attempts_per_minute' => $configured, 'cache.default' => 'array']);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(AttemptLimiterContract::class);
    app()->forgetInstance(FailedAttemptLimiterService::class);

    $brake = app(FailedAttemptLimiterService::class);
    $countedBeforeBlock = 0;

    while (! $brake->isBlocked('203.0.113.10') && $countedBeforeBlock < 10) {
        $brake->countFailure('203.0.113.10');
        $countedBeforeBlock++;
    }

    expect($brake->maxPerMinute())->toBe((int) $configured)
        ->and($countedBeforeBlock)->toBe($blockedAfter);
})->with([
    'minimum' => ['1', 1],
    'five' => ['5', 5],
]);

it('publishes api-keys.resource_metadata_url in the challenges at boot', function (): void {
    $url = 'https://api.example.com/.well-known/oauth-protected-resource';
    config(['api-keys.resource_metadata_url' => $url]);

    try {
        app()->getProvider(ApiKeysServiceProvider::class)->boot();

        expect(ApiKeyRejectionException::invalidToken()->render()->headers->get('WWW-Authenticate'))
            ->toBe('Bearer error="invalid_token", resource_metadata="'.$url.'"');
    } finally {
        ApiKeyRejectionException::setResourceMetadataUrl(null);
    }
});

it('fails at boot on a resource metadata URL that is not absolute https', function (): void {
    config(['api-keys.resource_metadata_url' => 'http://api.example.com/meta']);

    expect(fn () => app()->getProvider(ApiKeysServiceProvider::class)->boot())
        ->toThrow(InvalidArgumentException::class, 'The resource metadata URL must be an absolute https URL.');
});

it('fails api-keys:check when legacy warnings are on and their store cannot hold the claims', function (): void {
    app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);
    config([
        'api-keys.cache_store' => 'none',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
        'cache.stores.none' => ['driver' => 'null'],
    ]);
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle(new DateTimeImmutable('2027-01-01T00:00:00Z')));
    app()->forgetInstance(TokenCodecService::class);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The none cache store cannot hold the legacy-format warning claims')
        ->assertFailed();
});

it('does not judge the warning store while no legacy matcher is configured', function (): void {
    app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);
    config([
        'api-keys.cache_store' => 'none',
        'api-keys.legacy_matchers' => [],
        'cache.stores.none' => ['driver' => 'null'],
    ]);

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('legacy-format warning')
        ->assertSuccessful();
});

/**
 * Turns legacy warnings on with the package's warning gate on `$store`, apart from the default store and the attempt counters.
 */
function legacyWarningsOnStore(string $store): void
{
    useDefaultCacheStore('redis');
    app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);
    config([
        'api-keys.cache_store' => $store,
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
    ]);
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle(new DateTimeImmutable('2027-01-01T00:00:00Z')));
    app()->forgetInstance(TokenCodecService::class);
}

it('names the warning store, and warns about the array store outside tests', function (string $environment, bool $isWarned): void {
    legacyWarningsOnStore('array');
    app()->detectEnvironment(fn () => $environment);

    $command = $this->artisan('api-keys:check')
        ->expectsOutputToContain('Legacy-format warning gate: claims on the array cache store.');
    $isWarned
        ? $command->expectsOutputToContain('forgets the sent legacy-format warnings between runs')
        : $command->doesntExpectOutputToContain('forgets the sent legacy-format warnings between runs');
    $command->assertSuccessful();
})->with(['production' => ['production', true], 'testing' => ['testing', false]]);

it('fails api-keys:check when the warning store has no locks', function (): void {
    Cache::extend('lockless', fn () => Cache::repository(new class implements Store
    {
        public function get($key): mixed
        {
            return null;
        }

        public function many(array $keys): array
        {
            return [];
        }

        public function put($key, $value, $seconds): bool
        {
            return true;
        }

        public function putMany(array $values, $seconds): bool
        {
            return true;
        }

        public function increment($key, $value = 1): int|bool
        {
            return 1;
        }

        public function decrement($key, $value = 1): int|bool
        {
            return 0;
        }

        public function forever($key, $value): bool
        {
            return true;
        }

        public function forget($key): bool
        {
            return true;
        }

        public function flush(): bool
        {
            return true;
        }

        public function getPrefix(): string
        {
            return '';
        }

        // Laravel 13 adds touch() to the contract; Laravel 12 ignores the extra method.
        public function touch($key, $seconds): bool
        {
            return true;
        }
    }));
    config(['cache.stores.lockless' => ['driver' => 'lockless']]);
    legacyWarningsOnStore('lockless');

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The lockless cache store cannot hold the legacy-format warning claims')
        ->assertFailed();
});

it('leaves a warning gate the product bound to the product', function (): void {
    legacyWarningsOnStore('none');
    config(['cache.stores.none' => ['driver' => 'null']]);
    app()->instance(LegacyFormatWarningGateContract::class, new FakeLegacyFormatWarningGate);

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('legacy-format warning')
        ->assertSuccessful();
});

it('judges the warning store whenever the command would send warnings, matchers or not', function (mixed $warnDaysBefore, bool $isJudged): void {
    app()->instance(AttemptLimiterContract::class, new FakeAttemptLimiter);
    config([
        'api-keys.cache_store' => 'none',
        'api-keys.legacy_matchers' => [],
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
        'api-keys.legacy.warn_days_before' => $warnDaysBefore,
        'cache.stores.none' => ['driver' => 'null'],
    ]);

    $command = $this->artisan('api-keys:check');
    $isJudged ? $command->assertFailed() : $command->assertSuccessful();
})->with(['window open' => [90, true], 'window empty' => [0, false]]);

it('warns about the array store only for the array store', function (): void {
    legacyWarningsOnStore('file');
    app()->forgetInstance(AttemptLimiterContract::class);
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('The array cache store')
        ->expectsOutputToContain('Legacy-format warning gate: claims on the file cache store.')
        ->assertSuccessful();
});

/** Points quotas at `$quotaStore` and the application cache at `$defaultStore`. */
function checkWithStores(string $environment, string $defaultStore, ?string $quotaStore): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config([
        'cache.default' => $defaultStore,
        'api-keys.cache_store' => $quotaStore,
        'cache.stores.file' => ['driver' => 'file', 'path' => sys_get_temp_dir().'/api-keys-cache-clear-reach'],
        'cache.stores.dedicated' => ['driver' => 'file', 'path' => sys_get_temp_dir().'/api-keys-cache-clear-reach-dedicated'],
        'cache.stores.reversed-chain' => ['driver' => 'failover', 'stores' => ['file', 'dedicated']],
        'cache.stores.chain' => ['driver' => 'failover', 'stores' => ['dedicated', 'file']],
    ]);
    app()->forgetInstance(AttemptLimiterContract::class);
}

it('warns in production when cache:clear reaches the quota store, also behind a failover store', function (string $defaultStore, ?string $quotaStore, string $storeName): void {
    checkWithStores('production', $defaultStore, $quotaStore);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain("cache:clear and optimize:clear would reset the quotas and failed-attempt lockouts: the {$storeName} cache store shares its storage with the default cache store.")
        ->expectsOutputToContain('API keys configuration is ready')
        ->assertSuccessful();
})->with([
    'default store' => ['file', null, 'file'],
    'quota failover onto the default store' => ['file', 'chain', 'chain'],
    'default failover onto the quota store' => ['chain', 'dedicated', 'dedicated'],
    'second default failover target' => ['reversed-chain', 'dedicated', 'dedicated'],
]);

it('fails instead of looping when the default store definitions form a cycle', function (): void {
    checkWithStores('production', 'first', 'dedicated');
    config([
        'cache.stores.first' => ['driver' => 'failover', 'stores' => ['second']],
        'cache.stores.second' => ['driver' => 'failover', 'stores' => ['first']],
    ]);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('The quota cache stores form a cycle at first.')
        ->assertExitCode(1);
});

it('passes api-keys:check on a null default store when the quotas have their own', function (): void {
    checkWithStores('production', 'file', 'dedicated');
    config(['cache.default' => null]);

    $this->artisan('api-keys:check')
        ->doesntExpectOutputToContain('default cache store')
        ->expectsOutputToContain('Attempt limiter: Fixed windows on the dedicated cache store.')
        ->assertSuccessful();
});

it('names the null store when the quotas or the sent warnings would live on a null default store', function (): void {
    // The test fakes refuse to be built in production.
    $limiter = new FakeAttemptLimiter;
    checkWithStores('production', 'file', null);
    config(['cache.default' => null, 'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z']);

    $this->artisan('api-keys:check')->expectsOutputToContain('The null cache store keeps no attempt counters')->assertFailed();

    app()->instance(AttemptLimiterContract::class, $limiter);
    $this->artisan('api-keys:check')->expectsOutputToContain('The null cache store cannot hold the legacy-format warning claims')->assertFailed();
});

it('warns instead of failing when the default store cannot be built and the quotas have their own', function (Closure $build, string $reason): void {
    checkWithStores('production', 'broken', 'dedicated');
    config(['cache.stores.broken' => ['driver' => 'broken']]);
    Cache::extend('broken', $build);

    $this->artisan('api-keys:check')
        ->expectsOutputToContain("The default cache store broken cannot be built, so this check cannot tell whether cache:clear would reset the quotas and failed-attempt lockouts: {$reason}")
        ->expectsOutputToContain('API keys configuration is ready')
        ->assertSuccessful();
})->with([
    'missing library' => [fn () => throw new Error('Class "Missing\\Client" not found'), 'Class "Missing\\Client" not found'],
    'invalid settings' => [fn () => throw new InvalidArgumentException('Cache store [x] is not defined.'), 'Cache store [x] is not defined.'],
]);

it('accepts a dedicated quota store in production', function (): void {
    checkWithStores('production', 'file', 'dedicated');

    $this->artisan('api-keys:check')->doesntExpectOutputToContain('would reset')->assertSuccessful();
});

it('warns outside production too and stays silent in tests', function (): void {
    checkWithStores('staging', 'chain', 'chain');
    $this->artisan('api-keys:check')->expectsOutputToContain('would reset the quotas')->assertSuccessful();

    checkWithStores('testing', 'file', null);
    $this->artisan('api-keys:check')->doesntExpectOutputToContain('would reset')->assertSuccessful();
});

it('names the sent warnings when only they share the default store', function (): void {
    checkWithStores('production', 'file', null);
    config(['api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z']);
    app()->instance(AttemptLimiterContract::class, new CacheAttemptLimiterService(Cache::store('dedicated')));

    $this->artisan('api-keys:check')
        ->expectsOutputToContain('would reset the sent legacy-format warnings: the file cache store shares')
        ->assertSuccessful();
});
