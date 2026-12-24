<?php

declare(strict_types=1);

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\CacheClearReachService;

mutates(CacheClearReachService::class);

/** @param array<string, mixed> $connections */
function redisStoreOn(string $connection, array $connections): Store
{
    config(['database.redis' => ['client' => 'phpredis', ...$connections], 'cache.stores.redis-'.$connection => ['driver' => 'redis', 'connection' => $connection]]);

    return Cache::store('redis-'.$connection)->getStore();
}

it('compares Redis stores by server and database, whatever the connection is called', function (array $kept, bool $isReached): void {
    $connections = ['cache' => ['host' => '10.0.0.1', 'port' => '6379', 'database' => '1'], 'api_keys' => $kept];

    expect((new CacheClearReachService)->reaches(redisStoreOn('cache', $connections), redisStoreOn('api_keys', $connections)))->toBe($isReached);
})->with([
    'same database' => [['host' => '10.0.0.1', 'port' => 6379, 'database' => 1], true],
    'same database, default port' => [['host' => '10.0.0.1', 'database' => 1], true],
    'same database as a URL' => [['url' => 'redis://10.0.0.1:6379/1'], true],
    'other database' => [['host' => '10.0.0.1', 'port' => 6379, 'database' => 2], false],
    'no database, which is 0' => [['host' => '10.0.0.1', 'port' => 6379], false],
    'other port' => [['host' => '10.0.0.1', 'port' => 6380, 'database' => 1], false],
    'other server' => [['host' => '10.0.0.2', 'port' => 6379, 'database' => 1], false],
    'other server and no port' => [['host' => '10.0.0.2', 'database' => 1], false],
    'socket' => [['scheme' => 'unix', 'path' => '/run/redis.sock', 'database' => 1], false],
]);

it('reads a missing Redis database number as 0', function (): void {
    $connections = ['cache' => ['host' => '10.0.0.1'], 'api_keys' => ['host' => '10.0.0.1', 'database' => '0']];

    expect((new CacheClearReachService)->reaches(redisStoreOn('cache', $connections), redisStoreOn('api_keys', $connections)))->toBeTrue();
});

it('compares Redis sockets by path', function (string $path, bool $isReached): void {
    $socket = ['scheme' => 'unix', 'host' => '127.0.0.1', 'database' => 1];
    $connections = ['cache' => [...$socket, 'path' => '/run/cache.sock'], 'api_keys' => [...$socket, 'path' => $path]];

    expect((new CacheClearReachService)->reaches(redisStoreOn('cache', $connections), redisStoreOn('api_keys', $connections)))->toBe($isReached);
})->with(['same' => ['/run/cache.sock', true], 'other' => ['/run/api-keys.sock', false]]);

it('finds a Redis cluster node that both stores use', function (): void {
    $connections = ['clusters' => [
        'cache' => [['host' => '10.0.0.1', 'port' => 6379], ['host' => '10.0.0.2', 'port' => 6379]],
        'api_keys' => [['host' => '10.0.0.2', 'port' => 6379]],
        'other' => [['host' => '10.0.0.3', 'port' => 6379]],
    ]];
    $cache = redisStoreOn('cache', $connections);

    expect((new CacheClearReachService)->reaches($cache, redisStoreOn('api_keys', $connections)))->toBeTrue()
        ->and((new CacheClearReachService)->reaches($cache, redisStoreOn('other', $connections)))->toBeFalse();
});

it('compares database stores by database and table', function (array $kept, bool $isReached): void {
    $mysql = ['driver' => 'mysql', 'host' => '10.0.0.1', 'port' => 3306, 'database' => 'app', 'username' => 'app', 'password' => '', 'prefix' => ''];
    config([
        'database.connections.app' => $mysql,
        'database.connections.kept' => [...$mysql, ...($kept['connection'] ?? [])],
        'cache.stores.app' => ['driver' => 'database', 'connection' => 'app', 'table' => 'cache'],
        'cache.stores.kept' => ['driver' => 'database', 'connection' => 'kept', 'table' => $kept['table'] ?? 'cache'],
    ]);

    expect((new CacheClearReachService)->reaches(Cache::store('app')->getStore(), Cache::store('kept')->getStore()))->toBe($isReached);
})->with([
    'same table through another connection' => [[], true],
    'own table' => [['table' => 'api_key_cache'], false],
    'other database' => [['connection' => ['database' => 'other']], false],
    'other server' => [['connection' => ['host' => '10.0.0.2']], false],
    'other port' => [['connection' => ['port' => 3307]], false],
    'other socket' => [['connection' => ['unix_socket' => '/run/mysqld.sock']], false],
    'other schema' => [['connection' => ['search_path' => 'api']], false],
    'other table prefix' => [['connection' => ['prefix' => 'api_']], false],
]);

it('keeps in-memory SQLite connections apart', function (): void {
    foreach (['one', 'two'] as $name) {
        config([
            "database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            "cache.stores.{$name}" => ['driver' => 'database', 'connection' => $name, 'table' => 'cache'],
        ]);
    }

    expect((new CacheClearReachService)->reaches(Cache::store('one')->getStore(), Cache::store('two')->getStore()))->toBeFalse();
});

it('cannot compare database stores on a connection that hides its address', function (): void {
    $storeOn = fn (): DatabaseStore => new DatabaseStore(Mockery::mock(ConnectionInterface::class), 'cache');

    expect((new CacheClearReachService)->reaches($storeOn(), $storeOn()))->toBeFalse();
});

it('sees that clearing a directory also deletes the directories inside it', function (string $path, bool $isReached): void {
    config([
        'cache.stores.app' => ['driver' => 'file', 'path' => '/tmp/cache/data/'],
        'cache.stores.kept' => ['driver' => 'file', 'path' => $path],
    ]);

    expect((new CacheClearReachService)->reaches(Cache::store('app')->getStore(), Cache::store('kept')->getStore()))->toBe($isReached);
})->with([
    'same directory' => ['/tmp/cache/data', true],
    'same directory with a slash' => ['/tmp/cache/data/', true],
    'nested directory' => ['/tmp/cache/data/api-keys', true],
    'sibling with the same start' => ['/tmp/cache/data-api-keys', false],
    'parent directory' => ['/tmp/cache', false],
]);

it('compares Memcached stores by server', function (): void {
    $storeOn = function (string $host, int $port = 11211): MemcachedStore {
        $store = Mockery::mock(MemcachedStore::class);
        $store->allows('getMemcached')->andReturn(new class($host, $port)
        {
            public function __construct(private string $host, private int $port) {}

            /** @return list<array{host: string, port: int}> */
            public function getServerList(): array
            {
                return [['host' => $this->host, 'port' => $this->port, 'type' => 'TCP']];
            }
        });

        return $store;
    };

    expect((new CacheClearReachService)->reaches($storeOn('10.0.0.1'), $storeOn('10.0.0.1')))->toBeTrue()
        ->and((new CacheClearReachService)->reaches($storeOn('10.0.0.1'), $storeOn('10.0.0.2')))->toBeFalse()
        ->and((new CacheClearReachService)->reaches($storeOn('10.0.0.1'), $storeOn('10.0.0.1', 11212)))->toBeFalse();
});

it('treats one store as reached unless its driver refuses to be cleared', function (): void {
    $dynamoDb = Mockery::mock(DynamoDbStore::class);
    $array = Cache::store('array')->getStore();
    config(['cache.stores.file.path' => '/tmp/cache/data']);

    expect((new CacheClearReachService)->reaches($array, $array))->toBeTrue()
        ->and((new CacheClearReachService)->reaches($dynamoDb, $dynamoDb))->toBeFalse()
        ->and((new CacheClearReachService)->reaches($array, Cache::store('file')->getStore()))->toBeFalse()
        ->and((new CacheClearReachService)->reaches(Cache::store('file')->getStore(), $array))->toBeFalse();
});
