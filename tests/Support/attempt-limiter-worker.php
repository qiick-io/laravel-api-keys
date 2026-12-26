<?php

declare(strict_types=1);

/**
 * One "request" of the real-store concurrency test, run as its own PHP process
 * so that parallel workers race on the shared cache exactly like PHP-FPM
 * workers do. Prints 1 when the attempt was admitted, 0 when refused.
 *
 * Usage: php attempt-limiter-worker.php <store> <operation> <ip-or-key> <max> <start-at>
 * Stores: redis and memcached (CacheAttemptLimiterService); sqlite, mysql, mariadb and
 * pgsql (Laravel's database cache store, on the databases the CI smoke job starts).
 * Operations on the failed-attempt brake for an IP: guess (a failed guess) and
 * request / slow-request (a key that authenticates).
 * Full authentication against a day quota: quota (prints the status and Retry-After).
 * Operations on a raw counter key: hit (give the attempt back when over max),
 * hit-short (one-second hit), charge-short (three-second quota), decrement, forget, and count
 * (prints the stored value, or "missing"). setup (re)creates Laravel's cache table.
 */

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\MemcachedConnector;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Redis\RedisManager;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\SystemClockService;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeKeyAuthorizer;
use Qiick\ApiKeys\Testing\FixedEnvironment;
use Qiick\ApiKeys\Testing\FixedRandomSource;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\TokenCodecService;

require __DIR__.'/../../vendor/autoload.php';

[, $storeName, $operation, $key, $maxAttempts, $startAt] = $argv;

$database = in_array($storeName, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true) ? attemptLimiterRaceDatabase($storeName) : null;

$store = $database !== null ? new DatabaseStore($database, 'cache', 'api-keys-limiter-test:') : match ($storeName) {
    'redis' => new RedisStore(
        new RedisManager(new Container, 'phpredis', [
            'default' => [
                'host' => getenv('API_KEYS_REDIS_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('API_KEYS_REDIS_PORT') ?: 6379),
                'database' => 15,
            ],
        ]),
        'api-keys-limiter-test:',
    ),
    'memcached' => new MemcachedStore(
        (new MemcachedConnector)->connect([[
            'host' => getenv('API_KEYS_MEMCACHED_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('API_KEYS_MEMCACHED_PORT') ?: 11211),
            'weight' => 100,
        ]]),
        'api-keys-limiter-test:',
    ),
    default => throw new InvalidArgumentException('Unknown store '.$storeName),
};

$limiter = new CacheAttemptLimiterService(new Repository($store));

/**
 * The connection the CI databases smoke job starts for `$engine`. SQLite is a
 * shared file, since an in-memory database is private to each process.
 */
function attemptLimiterRaceDatabase(string $engine): Connection
{
    $password = getenv('API_KEYS_CLAIM_PASSWORD') !== false ? (string) getenv('API_KEYS_CLAIM_PASSWORD') : 'password';
    $port = (int) getenv('API_KEYS_CLAIM_PORT');
    $sqlitePath = sys_get_temp_dir().'/api-keys-limiter-race.sqlite';
    // Laravel resolves a missing SQLite file against base_path(), which a bare container lacks.
    touch($sqlitePath);
    $capsule = new Capsule;
    $capsule->addConnection(match ($engine) {
        'sqlite' => ['driver' => 'sqlite', 'database' => $sqlitePath, 'busy_timeout' => 10_000, 'journal_mode' => 'wal', 'transaction_mode' => 'IMMEDIATE'],
        'mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port ?: 3306, 'database' => 'api_keys_claim', 'username' => 'root', 'password' => $password],
        'mariadb' => ['driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => $port ?: 3307, 'database' => 'api_keys_claim', 'username' => 'root', 'password' => $password],
        'pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port ?: 5432, 'database' => 'api_keys_claim', 'username' => 'postgres', 'password' => $password],
    });

    return $capsule->getConnection();
}

/**
 * Laravel's own cache table (its create_cache_table migration).
 */
function createAttemptLimiterRaceTable(Connection $database): void
{
    $schema = $database->getSchemaBuilder();
    $schema->dropIfExists('cache');
    $schema->create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration')->index();
    });
}

$maxAttempts = (int) $maxAttempts;

$database?->getPdo();

if ($store instanceof RedisStore) {
    $store->connection();
}

$waitMicroseconds = (int) (((float) $startAt - microtime(true)) * 1_000_000);

if ($waitMicroseconds > 0) {
    usleep($waitMicroseconds);
}

echo match ($operation) {
    // A failed guess, as ApiKeyAuthenticationService handles it: refused early when the bucket is full, else counted.
    'guess' => (function () use ($limiter, $maxAttempts, $key): int {
        $brake = new FailedAttemptLimiterService($limiter, $maxAttempts);

        return ! $brake->isBlocked($key) && $brake->countFailure($key) ? 1 : 0;
    })(),
    // A valid key whose verification (lookup, hash, authorizer) takes 0 or 200 ms; it is only read against the brake.
    'request', 'slow-request' => (function () use ($limiter, $maxAttempts, $key, $operation): int {
        $brake = new FailedAttemptLimiterService($limiter, $maxAttempts);

        if ($brake->isBlocked($key)) {
            return 0;
        }

        usleep($operation === 'slow-request' ? 200_000 : 0);

        return $brake->isBlocked($key) ? 0 : 1;
    })(),
    'hit' => (function () use ($limiter, $maxAttempts, $key): int {
        if ($limiter->hit($key, 60) <= $maxAttempts) {
            return 1;
        }

        $limiter->decrement($key);

        return 0;
    })(),
    'hit-short' => $limiter->hit($key, 1),
    'charge-short' => (function () use ($limiter, $maxAttempts, $key): string {
        $window = $limiter->charge($key, 3, $maxAttempts);

        return $window['deadline'].':'.$window['count'];
    })(),
    'quota' => (function () use ($limiter, $maxAttempts, $key): string {
        putenv('QIICK_API_KEYS_ALLOW_FAKES=1');
        $codec = new TokenCodecService(
            productPrefix: 'tst',
            environment: new FixedEnvironment(TokenEnvironmentEnum::Test),
            random: new FixedRandomSource('isolated-database-quota-test-fixture'),
        );
        $issued = $codec->issue();
        $record = (new InMemoryApiKeyRecord(publicId: $key, keyPrefix: $issued->keyPrefix, keyHash: $issued->keyHash, scopes: ['items:read']))
            ->withRateLimitPerMinute(1000)
            ->withRateLimitPerDay($maxAttempts);
        $authenticator = new ApiKeyAuthenticationService(
            codec: $codec,
            repository: new FakeApiKeyRepository([$record]),
            authorizer: new FakeKeyAuthorizer,
            vocabulary: new ArrayScopeVocabulary(['items:read']),
            ipAllowlist: new IpAllowlistService,
            usageRecorder: new ApiKeyUsageService,
            clock: new SystemClockService,
            attemptLimiter: $limiter,
        );

        try {
            $authenticator->authenticate($issued->plainText, new KeyContextData(ip: '192.0.2.1', isPerimeterRequired: false));

            return '200';
        } catch (ApiKeyRejectionException $rejection) {
            return $rejection->getStatusCode().':'.$rejection->render()->headers->get('Retry-After');
        }
    })(),
    'decrement' => (function () use ($limiter, $key): int {
        $limiter->decrement($key);

        return 0;
    })(),
    'setup' => (function () use ($database): int {
        createAttemptLimiterRaceTable($database ?? throw new InvalidArgumentException('setup needs a database store'));

        return 1;
    })(),
    'forget' => (int) $store->forget($key) & (int) $store->forget($key.':timer'),
    'count' => is_numeric($counter = $store->get($key)) ? (string) (int) $counter : 'missing',
    default => throw new InvalidArgumentException('Unknown operation '.$operation),
};
