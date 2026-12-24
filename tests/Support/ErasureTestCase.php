<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyErasureRepositoryContract;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;

/**
 * Gives each erasure, export and schema check a private product database. The database cache
 * variant uses a second private connection, like a separate cache backend.
 */
abstract class ErasureTestCase extends PackageTestCase
{
    public const string LEGACY_CUTOFF = '2038-01-01T00:00:00+00:00';

    public const string FIXTURE_CEILING = '00000000-0000-7000-8000-000000000001';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        $app['config']->set('database.default', 'api_keys_erasure');
        $app['config']->set('database.connections.api_keys_erasure', $this->productDatabase($sqlite));
        $app['config']->set('database.connections.api_keys_erasure_cache', $sqlite);
        $app['config']->set('cache.default', 'array');
        $attemptCachePath = sys_get_temp_dir().'/api-keys-erasure-'.Str::uuid();
        $app['config']->set('cache.stores.api-key-attempts', ['driver' => 'file', 'path' => $attemptCachePath]);
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($attemptCachePath));
        $app['config']->set('cache.stores.database', [
            'driver' => 'database',
            'connection' => 'api_keys_erasure_cache',
            'table' => 'cache',
        ]);
        $app['config']->set('api-keys.cache_store', getenv('API_KEYS_ERASURE_CACHE_STORE') === 'database' ? 'database' : 'api-key-attempts');
        $app['config']->set('api-keys.legacy.accept_until', self::LEGACY_CUTOFF);
        $app->bind(ApiKeyErasureRepositoryContract::class, ReferenceErasureRepository::class);
        $app->bind(ApiKeyExportRepositoryContract::class, ReferenceExportRepository::class);
    }

    /**
     * The database matrix provisions an empty database for this run on the
     * local container. Unit tests use SQLite in memory.
     *
     * @param  array{driver: string, database: string, prefix: string, foreign_key_constraints: bool}  $sqlite
     * @return array<string, int|string|bool>
     */
    private function productDatabase(array $sqlite): array
    {
        $engine = getenv('API_KEYS_ERASURE_DB_ENGINE') ?: 'sqlite';

        if ($engine === 'sqlite') {
            return $sqlite;
        }

        $database = getenv('API_KEYS_ERASURE_DB_DATABASE');

        if (! is_string($database) || preg_match('/^api_keys_erasure_[a-z0-9_]+$/D', $database) !== 1) {
            throw new \InvalidArgumentException('Erasure tests require a dedicated api_keys_erasure_* database.');
        }

        $port = match ($engine) {
            'mysql' => 3306,
            'mariadb' => 3307,
            'pgsql' => 5432,
            default => throw new \InvalidArgumentException('The erasure test database engine is unsupported.'),
        };

        return [
            'driver' => $engine,
            'host' => '127.0.0.1',
            'port' => (int) getenv('API_KEYS_ERASURE_DB_PORT') ?: $port,
            'database' => $database,
            'username' => $engine === 'pgsql' ? 'postgres' : 'root',
            'password' => (string) getenv('API_KEYS_ERASURE_DB_PASSWORD'),
            'charset' => $engine === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
        ];
    }

    /**
     * The reference api_keys schema, with the product's user table and its
     * principal key referenced by credential ceilings.
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });

        Schema::create('principals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        Schema::getConnection()->table('principals')->insert(['id' => self::FIXTURE_CEILING]);

        Schema::create('api_keys', function (Blueprint $table): void {
            ReferenceApiKeysSchema::define($table, Schema::getConnection()->getDriverName());
        });

        Schema::connection('api_keys_erasure_cache')->create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        Schema::connection('api_keys_erasure_cache')->create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });
    }

    /** Each check gets the same empty fixture schema on persistent engines. */
    protected function destroyDatabaseMigrations(): void
    {
        Schema::drop('api_keys');
        Schema::drop('principals');
        Schema::drop('users');
    }
}
