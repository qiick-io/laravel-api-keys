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
    private const string DEFAULT_REDIS_PORT = '6379';

    /**
     * shortcut: compares configured addresses, so two names for one server
     * (`localhost` and `127.0.0.1`) look separate. Resolve them if a product hits it.
     */
    public function reaches(Store $cleared, Store $kept): bool
    {
        return match (true) {
            // It refuses to be cleared.
            $cleared instanceof DynamoDbStore => false,
            $cleared === $kept => true,
            $cleared instanceof RedisStore && $kept instanceof RedisStore => array_intersect($this->redisDatabases($cleared), $this->redisDatabases($kept)) !== [],
            $cleared instanceof DatabaseStore && $kept instanceof DatabaseStore => $this->databaseTable($cleared) === $this->databaseTable($kept),
            // Flushing a directory deletes the directories inside it.
            $cleared instanceof FileStore && $kept instanceof FileStore => str_starts_with(rtrim($kept->getDirectory(), '/').'/', rtrim($cleared->getDirectory(), '/').'/'),
            $cleared instanceof MemcachedStore && $kept instanceof MemcachedStore => array_intersect($this->memcachedServers($cleared), $this->memcachedServers($kept)) !== [],
            default => false,
        };
    }

    /**
     * Read from the configuration: resolving the connection would open it.
     *
     * @return list<string> one `host:port/database` per node
     */
    private function redisDatabases(RedisStore $store): array
    {
        $name = new ReflectionProperty(RedisStore::class, 'connection')->getValue($store);
        $name = is_string($name) && $name !== '' ? $name : 'default';
        $connection = config("database.redis.{$name}");
        $nodes = is_array($connection) ? [$connection] : config("database.redis.clusters.{$name}");
        $databases = [];

        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $settings = is_array($node) ? array_filter($node, is_string(...), ARRAY_FILTER_USE_KEY) : [];
            $parsed = (new ConfigurationUrlParser)->parseConfiguration($settings);
            $databases[] = $this->text($parsed['path'] ?? $parsed['host'] ?? '').':'.$this->text($parsed['port'] ?? self::DEFAULT_REDIS_PORT).'/'.$this->text($parsed['database'] ?? '0');
        }

        return $databases;
    }

    /** @return list<string> */
    private function databaseTable(DatabaseStore $store): array
    {
        $connection = $store->getConnection();
        $table = $this->text(new ReflectionProperty(DatabaseStore::class, 'table')->getValue($store));

        if (! $connection instanceof Connection) {
            return [$connection::class, $table];
        }

        $database = $connection->getDatabaseName();

        return [
            // Every in-memory SQLite connection is its own database.
            $database === ':memory:' ? (string) $connection->getName() : $connection->getDriverName(),
            $this->text($connection->getConfig('host')),
            $this->text($connection->getConfig('port')),
            $this->text($connection->getConfig('unix_socket')),
            $this->text($connection->getConfig('search_path')),
            $database,
            $connection->getTablePrefix().$table,
        ];
    }

    /** @return list<string> */
    private function memcachedServers(MemcachedStore $store): array
    {
        $servers = [];

        foreach ($store->getMemcached()->getServerList() as $server) {
            $servers[] = is_array($server) ? $this->text($server['host'] ?? '').':'.$this->text($server['port'] ?? '') : '';
        }

        return $servers;
    }

    /** A setting can be a string, a number or, for read and write hosts, a list. */
    private function text(mixed $setting): string
    {
        return is_scalar($setting) ? (string) $setting : (string) json_encode($setting);
    }
}
