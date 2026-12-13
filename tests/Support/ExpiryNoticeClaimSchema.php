<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

/**
 * The minimal `api_keys` slice the four-engine claim smoke creates. Test-only
 * DDL: products own their schema (docs/reference-schema.md).
 */
final class ExpiryNoticeClaimSchema
{
    /**
     * Minimal `api_keys` slice used by the four-engine CAS smoke.
     */
    public static function createTableSqlite(): string
    {
        return <<<'SQL'
            CREATE TABLE api_keys (
                public_id TEXT PRIMARY KEY NOT NULL,
                expires_at TEXT NULL,
                revoked_at TEXT NULL,
                expiry_notified_at TEXT NULL,
                expiry_notice_claimed_at TEXT NULL,
                expiry_notice_claim_token TEXT NULL
            )
            SQL;
    }

    public static function createTableMysql(): string
    {
        return <<<'SQL'
            CREATE TABLE api_keys (
                public_id CHAR(36) PRIMARY KEY NOT NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                expiry_notified_at DATETIME NULL,
                expiry_notice_claimed_at DATETIME NULL,
                expiry_notice_claim_token VARCHAR(64) NULL
            )
            SQL;
    }

    public static function createTablePgsql(): string
    {
        return <<<'SQL'
            CREATE TABLE api_keys (
                public_id UUID PRIMARY KEY NOT NULL,
                expires_at TIMESTAMPTZ NULL,
                revoked_at TIMESTAMPTZ NULL,
                expiry_notified_at TIMESTAMPTZ NULL,
                expiry_notice_claimed_at TIMESTAMPTZ NULL,
                expiry_notice_claim_token VARCHAR(64) NULL
            )
            SQL;
    }
}
