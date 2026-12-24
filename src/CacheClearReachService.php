<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use ReflectionProperty;

/**
 * @internal Tells whether emptying one cache store also empties another.
 *
 * `cache:clear` empties what is behind the default store, not its prefix: the
 * whole Redis database, cache table, directory or Memcached server. A second
 * store on the same storage loses its entries too.
 */
final class CacheClearReachService
{
    private const int DEFAULT_REDIS_PORT = 6379; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /**
     * shortcut: compares configured addresses, so two names for one server
     * (`localhost` and `127.0.0.1`) look separate. Resolve them if a product hits it.
     */
    public function reaches(Store $cleared, Store $kept): bool
    {
        // DynamoDB refuses to be cleared.
        if ($cleared instanceof DynamoDbStore) {
            return false;
        }

        if ($cleared === $kept) {
            return true;
        }

        if ($cleared instanceof FileStore && $kept instanceof FileStore) {
            // Clearing a directory deletes the directories inside it.
            return str_starts_with(rtrim($kept->getDirectory(), '/').'/', rtrim($cleared->getDirectory(), '/').'/');
        }

        if ($cleared::class !== $kept::class) {
            return false;
        }

        $clearedStorages = $this->storages($cleared);

        // Loose on purpose: a port or database number can be configured as a string.
        return array_any($this->storages($kept), static fn (array $storage): bool => in_array($storage, $clearedStorages));
    }

    /** @return list<array<array-key, mixed>> one address per server, database or table behind the store */
    private function storages(Store $store): array
    {
        return match (true) {
            $store instanceof RedisStore => $this->redisDatabases($store),
            $store instanceof DatabaseStore => $this->databaseTables($store),
            $store instanceof MemcachedStore => array_values(array_map(static fn (mixed $server): array => Arr::only((array) $server, ['host', 'port']), $store->getMemcached()->getServerList())),
            default => [],
        };
    }

    /**
     * Read from the configuration: resolving the connection would open it.
     *
     * @return list<array<array-key, mixed>>
     */
    private function redisDatabases(RedisStore $store): array
    {
        $name = new ReflectionProperty(RedisStore::class, 'connection')->getValue($store);
        $name = is_string($name) ? $name : 'default';
        $connection = config("database.redis.{$name}");
        $nodes = is_array($connection) ? [$connection] : config("database.redis.clusters.{$name}");
        $databases = [];

        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $settings = is_array($node) ? array_filter($node, is_string(...), ARRAY_FILTER_USE_KEY) : [];
            $parsed = (new ConfigurationUrlParser)->parseConfiguration($settings);
            $databases[] = [$parsed['path'] ?? $parsed['host'] ?? null, $parsed['port'] ?? self::DEFAULT_REDIS_PORT, $parsed['database'] ?? 0];
        }

        return $databases;
    }

    /** @return list<array<array-key, mixed>> */
    private function databaseTables(DatabaseStore $store): array
    {
        $connection = $store->getConnection();
        $table = new ReflectionProperty(DatabaseStore::class, 'table')->getValue($store);

        if (! $connection instanceof Connection || ! is_string($table)) {
            return [];
        }

        $database = $connection->getDatabaseName();

        return [[
            $connection->getConfig('host'),
            $connection->getConfig('port'),
            $connection->getConfig('unix_socket'),
            $connection->getConfig('search_path'),
            $database,
            // Every in-memory SQLite connection is its own database.
            $database === ':memory:' ? $connection->getName() : null,
            $connection->getTablePrefix().$table,
        ]];
    }
}
