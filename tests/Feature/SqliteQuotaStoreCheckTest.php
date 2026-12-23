<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Tests\Support\ReferenceApiKeysSchema;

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

/** @param array<string, mixed> $settings */
function useSqliteQuotaStore(string $databasePath, array $settings): void
{
    touch($databasePath);
    config([
        'database.connections.quota' => [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            ...$settings,
        ],
        'cache.stores.database.connection' => 'quota',
        'cache.default' => 'database',
    ]);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(AttemptLimiterContract::class);
    Cache::purge('database');
}

/**
 * Laravel's default SQLite connection uses DEFERRED transactions. Concurrent
 * quota writes then answer 503, so the check must name the connection settings.
 */
it('warns when a file SQLite quota store cannot queue concurrent writes', function (array $settings): void {
    $databasePath = sys_get_temp_dir().'/api-keys-quota-'.bin2hex(random_bytes(8)).'.sqlite';
    useSqliteQuotaStore($databasePath, $settings);

    try {
        $this->artisan('api-keys:check')
            ->expectsOutputToContain('Set transaction_mode to IMMEDIATE and busy_timeout')
            ->assertSuccessful();
    } finally {
        @unlink($databasePath);
    }
})->with([
    'laravel defaults' => [['busy_timeout' => null, 'transaction_mode' => 'DEFERRED']],
    'no transaction mode' => [['busy_timeout' => 5000]],
    'no busy timeout' => [['busy_timeout' => 0, 'transaction_mode' => 'IMMEDIATE']],
]);

it('accepts a file SQLite quota store with a write lock and a busy timeout', function (string $transactionMode): void {
    $databasePath = sys_get_temp_dir().'/api-keys-quota-'.bin2hex(random_bytes(8)).'.sqlite';
    useSqliteQuotaStore($databasePath, ['busy_timeout' => 5000, 'transaction_mode' => $transactionMode]);

    try {
        $this->artisan('api-keys:check')->doesntExpectOutputToContain('busy_timeout')->assertSuccessful();
    } finally {
        @unlink($databasePath);
    }
})->with(['IMMEDIATE', 'immediate', 'EXCLUSIVE']);
