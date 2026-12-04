<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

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
        $table->id();
        $table->uuid('public_id')->unique();
        $table->string('name');
        $table->text('description')->nullable();
        self::caseExact($table->string('key_prefix', 32)->unique(), $driver);
        self::caseExact($table->string('key_hash', 255)->unique(), $driver);
        $table->unsignedSmallInteger('token_version')->default(1);
        $table->string('hash_algorithm', 16)->default('sha256');
        self::caseExact($table->string('previous_key_prefix', 32)->nullable()->index(), $driver);
        self::caseExact($table->string('previous_key_hash', 255)->nullable(), $driver);
        $table->dateTime('previous_key_valid_until')->nullable();
        $table->string('credential_kind', 16)->default('api_key');
        $table->uuid('oauth_client_id')->nullable()->index();
        $table->uuid('organisation_id')->nullable()->index();
        $table->uuid('owner_principal_id')->index();
        $table->foreignUuid('ceiling_principal_id')->nullable()->index()->constrained('principals')->restrictOnDelete();
        $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
        $table->json('scopes');
        $table->json('ip_allowlist')->nullable();
        $table->json('restrictions')->nullable();
        $table->unsignedInteger('rate_limit_per_minute')->nullable();
        $table->unsignedInteger('rate_limit_per_day')->nullable();
        $table->unsignedInteger('rate_limit_per_month')->nullable();
        $table->json('metadata')->nullable();
        $table->dateTime('expires_at')->nullable()->index();
        $table->dateTime('expiry_notified_at')->nullable();
        $table->dateTime('expiry_notice_claimed_at')->nullable();
        self::caseExact($table->string('expiry_notice_claim_token', 64)->nullable(), $driver);
        $table->dateTime('last_used_at')->nullable();
        $table->string('last_used_ip', 45)->nullable();
        $table->string('last_used_user_agent', 512)->nullable();
        $table->dateTime('last_rotated_at')->nullable();
        $table->dateTime('exposed_at')->nullable()->index();
        $table->string('exposure_source', 64)->nullable();
        $table->dateTime('revoked_at')->nullable()->index();
        $table->foreignId('revoked_by')->nullable()->index()->constrained('users')->nullOnDelete();
        $table->string('revocation_reason', 32)->nullable();
        $table->text('revocation_note')->nullable();
        $table->dateTime('created_at');
        $table->dateTime('updated_at');
        $table->index(['credential_kind', 'revoked_at']);
    }

    /** PostgreSQL and SQLite compare text byte for byte by default. */
    private static function caseExact(ColumnDefinition $column, string $driver): void
    {
        if (isset(self::BINARY_COLLATIONS_BY_DRIVER[$driver])) {
            $column->collation(self::BINARY_COLLATIONS_BY_DRIVER[$driver]);
        }
    }
}
