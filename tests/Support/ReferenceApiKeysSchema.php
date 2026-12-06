<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Database\Schema\Blueprint;

/**
 * The `api_keys` table of docs/reference-schema.md as a Laravel blueprint, so
 * the erasure, export and engine tests run against the documented contract.
 * Test-only DDL: products own their migrations.
 */
final class ReferenceApiKeysSchema
{
    /**
     * Columns compared byte for byte. A PAD SPACE or case-insensitive collation
     * would let `abc ` or `ABC` find the row stored as `abc`.
     */
    public const array CASE_EXACT_COLUMNS = [
        'key_prefix',
        'key_hash',
        'previous_key_prefix',
        'previous_key_hash',
        'expiry_notice_claim_token',
    ];

    /** NO PAD binary collations: MySQL 8's `utf8mb4_bin` still pads trailing spaces. */
    public const array BINARY_COLLATIONS_BY_DRIVER = [
        'mysql' => 'utf8mb4_0900_bin',
        'mariadb' => 'utf8mb4_nopad_bin',
    ];

    public static function define(Blueprint $table, string $driver): void
    {
        $migration = require __DIR__.'/../../database/stubs/create_api_keys_table.php.stub';
        $migration->define($table, $driver);
    }
}
