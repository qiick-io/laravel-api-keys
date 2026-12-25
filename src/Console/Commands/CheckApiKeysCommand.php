<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Console\Commands;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemoizedStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\CacheClearReachService;
use Qiick\ApiKeys\CacheLegacyFormatWarningGateService;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\Services\ApiKeySchemaService;
use Qiick\ApiKeys\TokenCodecService;
use ReflectionProperty;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function Illuminate\Support\enum_value;

/**
 * @api Deploy-time check: `php artisan api-keys:check` fails (exit 1) when the
 * package cannot work as configured.
 *
 * It re-validates the settings, checks that `app.timezone` is UTC, builds the
 * {@see TokenCodecService} (product prefix, token version, environment), and resolves the bound {@see AttemptLimiterContract}
 * and prints which one is active. It fails on a store that cannot keep or lock
 * attempt windows, including every failover store. It rejects the array
 * store in production and warns on file stores (local filesystem locks). It
 * also warns when `cache:clear` would empty the quota store.
 * Boot deliberately skips the store so artisan keeps working; run this
 * command in the deploy pipeline.
 */
final class CheckApiKeysCommand extends Command
{
    private CacheClearReachService $cacheClearReach;

    protected $signature = 'api-keys:check {--database= : The connection that owns the api_keys table}';

    protected $description = 'Check that the API keys package can run with this configuration';

    public function handle(ApiKeySchemaService $schema, CacheClearReachService $cacheClearReach): int
    {
        $this->cacheClearReach = $cacheClearReach;

        try {
            // This provider registers the command, so it is always loaded here.
            /** @var ApiKeysServiceProvider $provider */
            $provider = $this->laravel->getProvider(ApiKeysServiceProvider::class);
            $provider->validateConfiguration();

            $this->line('Attempt limiter: '.$this->describeAttemptLimiter($this->laravel->make(AttemptLimiterContract::class)));
            $this->checkLegacyWarningGate($this->laravel->make(LegacyFormatWarningGateContract::class));
            // Builds the environment resolver too: product prefix, token version and environment.
            $this->laravel->make(TokenCodecService::class);

            // Expiry, grace and lease comparisons assume UTC timestamps (RFC 3339 on the wire).
            if (config('app.timezone') !== 'UTC') {
                throw new \RuntimeException('app.timezone must be UTC: API key timestamps are stored and compared in UTC.');
            }
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $connection = $this->option('database');

        try {
            $problems = $schema->problems(Schema::connection(is_string($connection) ? $connection : null));
        } catch (QueryException|\InvalidArgumentException) {
            $this->error('Unable to inspect table [api_keys] on the selected write connection.');

            return self::FAILURE;
        }

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error(OutputFormatter::escape($problem));
            }

            $this->error('Apply the current product-owned api_keys schema. For a beta database, recreate the table as described in UPGRADING.md (Upgrading from a beta).');

            return self::FAILURE;
        }

        $this->info('API keys configuration is ready.');

        return self::SUCCESS;
    }

    /**
     * The package's legacy-warning gate claims each warning with a cache lock
     * and marks it sent on `api-keys.cache_store`. Checked whenever
     * `api-keys:notify-expiring` would send warnings: a cut-off is set and the
     * warning window is not empty. The null store would never record a
     * warning as sent, a store without locks throws on the first claim, and
     * the array store forgets between runs.
     *
     * @throws \RuntimeException when the store cannot hold the claims
     */
    private function checkLegacyWarningGate(LegacyFormatWarningGateContract $gate): void
    {
        /** @var ApiKeysServiceProvider $provider registers this command, so it is loaded */
        $provider = $this->laravel->getProvider(ApiKeysServiceProvider::class);
        $isSending = LegacyCutoffService::parse(config('api-keys.legacy.accept_until')) !== null
            // Boot already refused anything below 0, so the minimum here changes nothing.
            && $provider->wholeNumberSetting('api-keys.legacy.warn_days_before', 0) > 0; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

        if (! $gate instanceof CacheLegacyFormatWarningGateService || ! $isSending) {
            return;
        }

        $configuredStore = config('api-keys.cache_store');
        $storeName = is_string($configuredStore) ? $configuredStore : $this->defaultStoreName();
        $store = Cache::store($storeName)->getStore();

        if ($store instanceof NullStore || ! $store instanceof LockProvider) {
            throw new \RuntimeException("The {$storeName} cache store cannot hold the legacy-format warning claims (it needs locks and must keep what it stores). Use redis, memcached, dynamodb or database, or bind your own LegacyFormatWarningGateContract.");
        }

        if ($store instanceof ArrayStore && ! $this->laravel->environment('testing')) {
            $this->warn('The array cache store forgets the sent legacy-format warnings between runs: each run of api-keys:notify-expiring sends them again.');
        }

        $this->checkSurvivesCacheClear($store, $storeName, 'the sent legacy-format warnings');
        $this->line("Legacy-format warning gate: claims on the {$storeName} cache store.");
    }

    /**
     * Names the active limiter and checks whether its bound store can
     * coordinate updates or is suitable only on one server or in tests.
     *
     * @throws \RuntimeException when the store cannot keep or coordinate attempt windows
     */
    private function describeAttemptLimiter(AttemptLimiterContract $limiter): string
    {
        if (! $limiter instanceof CacheAttemptLimiterService) {
            return $limiter::class.' (bound by the application).';
        }

        $repository = $limiter->cacheRepository();
        $storeName = ($repository instanceof LaravelCacheRepository ? $repository->getName() : null) ?? 'unnamed';
        $store = $repository->getStore();

        foreach ($this->leafStores($store, $storeName) as [$leafStore, $leafStoreName]) {
            $this->checkQuotaStore($leafStore, $leafStoreName);
        }

        $this->checkSurvivesCacheClear($store, $storeName, 'the quotas and failed-attempt lockouts');

        return "Fixed windows on the {$storeName} cache store.";
    }

    /**
     * A DEFERRED transaction reads before it takes the write lock, so SQLite refuses concurrent
     * quota writes at once, whatever the timeout, and those requests are answered 503.
     */
    private function warnAboutSqliteLocking(ConnectionInterface $connection, string $storeName): void
    {
        if (! $connection instanceof SQLiteConnection || $connection->getDatabaseName() === ':memory:') {
            return;
        }

        $transactionMode = $connection->getConfig('transaction_mode');
        $isWriteLockedFirst = is_string($transactionMode) && in_array(strtoupper($transactionMode), ['IMMEDIATE', 'EXCLUSIVE'], true);

        // The connection's own value: PDO sets a timeout when the configuration has none.
        $busyTimeout = $connection->scalar('PRAGMA busy_timeout');

        if (! $isWriteLockedFirst || ! is_numeric($busyTimeout) || $busyTimeout < 1) {
            $this->warn("The {$storeName} cache store counts attempts on SQLite without IMMEDIATE transactions and a busy timeout: concurrent API requests can be answered 503. Set transaction_mode to IMMEDIATE and busy_timeout (for example 5000) on its database connection.");
        }
    }

    /**
     * Called for every failover target: each can receive quota operations when an earlier store fails.
     *
     * @throws \RuntimeException when the store cannot keep or coordinate attempt windows
     */
    private function checkQuotaStore(Store $store, string $storeName): void
    {
        if ($store instanceof NullStore) {
            throw new \RuntimeException('The null cache store keeps no attempt counters: the rate limits and the failed-attempt limiter would be off. Set api-keys.cache_store to a real store.');
        }

        if (! $store instanceof LockProvider) {
            throw new \RuntimeException("The {$storeName} cache store cannot lock attempt windows. Set api-keys.cache_store to a store that supports locks, or bind your own AttemptLimiterContract.");
        }

        if ($store instanceof FileStore) {
            $this->warn('The file cache store only coordinates workers sharing its filesystem. For distributed workers use redis, memcached, dynamodb, or database on MySQL/PostgreSQL.');
        }

        if ($store instanceof DatabaseStore && $store->getConnection()->getDatabaseName() === ':memory:') {
            $this->warn('The in-memory SQLite cache store keeps attempt counters per connection. Use a shared quota store in production.');
        }

        if ($store instanceof DatabaseStore) {
            $this->warnAboutSqliteLocking($store->getConnection(), $storeName);
        }

        if ($store instanceof ArrayStore && ! $this->laravel->environment('testing')) {
            if ($this->laravel->environment('production')) {
                throw new \RuntimeException('The array cache store keeps attempt counters per process: production limits need shared counters. Set api-keys.cache_store to a shared store.');
            }

            $this->warn('The array cache store keeps attempt counters per process: the limits do not hold across requests outside tests.');
        }
    }

    /**
     * `cache:clear` and `optimize:clear` empty the default store, and upgrade
     * scripts run them: state on the same storage would start again at each upgrade.
     * The package may not use the default store at all, so one that cannot be built only warns.
     *
     * @throws \RuntimeException when the store definitions form a cycle or name no store
     */
    private function checkSurvivesCacheClear(Store $store, string $storeName, string $state): void
    {
        if ($this->laravel->environment('testing')) {
            return;
        }

        $defaultStoreName = $this->defaultStoreName();

        try {
            $clearedStores = $this->leafStores(Cache::store($defaultStoreName)->getStore(), $defaultStoreName);
        } catch (\RuntimeException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            // A missing driver library is an Error, an undefined store an InvalidArgumentException.
            $this->warn(OutputFormatter::escape("The default cache store {$defaultStoreName} cannot be built, so this check cannot tell whether cache:clear would reset {$state}: {$exception->getMessage()}"));

            return;
        }

        foreach ($this->leafStores($store, $storeName) as [$keptStore]) {
            foreach ($clearedStores as [$clearedStore]) {
                if (! $this->cacheClearReach->reaches($clearedStore, $keptStore)) {
                    continue;
                }

                $this->warn("cache:clear and optimize:clear would reset {$state}: the {$storeName} cache store shares its storage with the default cache store. Set API_KEYS_CACHE_STORE to a store with its own database table or Redis database (README, Quotas).");

                return;
            }
        }
    }

    /** Laravel reads a null `cache.default` (`CACHE_STORE=null`) as its null store. */
    private function defaultStoreName(): string
    {
        return config('cache.default') === null ? 'null' : config()->string('cache.default');
    }

    /**
     * The stores that hold the data, behind any failover or memoized store.
     *
     * @param  list<Store>  $wrappingStores
     * @return list<array{Store, string}>
     *
     * @throws \RuntimeException when the store definitions form a cycle or name no store
     */
    private function leafStores(Store $store, string $storeName, array $wrappingStores = []): array
    {
        $backingStores = $this->backingStores($store, $storeName, $wrappingStores);

        if ($backingStores === []) {
            return [[$store, $storeName]];
        }

        $leafStores = [];

        foreach ($backingStores as [$backingStore, $backingStoreName]) {
            array_push($leafStores, ...$this->leafStores($backingStore, $backingStoreName, [...$wrappingStores, $store]));
        }

        return $leafStores;
    }

    /**
     * The stores directly behind a failover or memoized store; none for any other store.
     *
     * @param  list<Store>  $wrappingStores
     * @return list<array{Store, string}>
     *
     * @throws \RuntimeException when the store definitions form a cycle or name no store
     */
    private function backingStores(Store $store, string $storeName, array $wrappingStores): array
    {
        if (! $store instanceof FailoverStore && ! $store instanceof MemoizedStore) {
            return [];
        }

        if (in_array($store, $wrappingStores, true)) {
            throw new \RuntimeException("The quota cache stores form a cycle at {$storeName}. Remove the cycle from the cache store definitions.");
        }

        // Laravel 12 and 13 have no accessors for the resolved backing stores.
        if ($store instanceof MemoizedStore) {
            /** @var LaravelCacheRepository $backingRepository */
            $backingRepository = new ReflectionProperty(MemoizedStore::class, 'repository')->getValue($store);

            return [[$backingRepository->getStore(), $backingRepository->getName() ?? $storeName]];
        }

        /** @var CacheManager $manager */
        $manager = new ReflectionProperty(FailoverStore::class, 'cache')->getValue($store);
        /** @var array<array-key, mixed> $backingStoreNames */
        $backingStoreNames = new ReflectionProperty(FailoverStore::class, 'stores')->getValue($store);

        if ($backingStoreNames === []) {
            throw new \RuntimeException("The {$storeName} cache store has no backing stores. Configure its stores in cache.stores.");
        }

        $backingStores = [];

        foreach ($backingStoreNames as $backingStoreName) {
            $name = enum_value($backingStoreName);

            if (! is_string($name) && ! is_int($name)) {
                throw new \RuntimeException("The {$storeName} cache store must list named backing stores in cache.stores.");
            }

            $name = (string) $name;
            $backingStores[] = [$manager->store($name)->getStore(), $name];
        }

        return $backingStores;
    }
}
