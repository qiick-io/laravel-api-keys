<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Portable SQL for the expiry-notice claim lease, for the product's repository.
 *
 * Claim sets `expiry_notice_claimed_at` and `expiry_notice_claim_token` only
 * when the key is still active, the notice is unsent, the row still has the
 * `expires_at` the command selected, and it is either unclaimed or the prior
 * claim is older than the lease. Mark and release apply only while the row holds
 * that same token and `expires_at`: a run whose lease expired cannot touch the next run's claim,
 * and a rotation in between is never stamped as notified.
 *
 * `expires_at` is matched within {@see expiryWindow()}, not by equality, so a
 * product that keeps more or less sub-second precision than the column (MySQL
 * `DATETIME` truncates or rounds fractions) still matches. Bind both bounds like
 * every other timestamp of the column: the same layout and, for
 * `TIMESTAMPTZ`, an explicit offset. A binding in the wrong time zone matches
 * nothing; `api-keys:notify-expiring` warns when it claims none of the notices
 * it tried. Success stamps
 * `expiry_notified_at` and clears the claim. Engines prove atomicity via
 * affected-row count === 1.
 */
final class ExpiryNoticeClaimSqlService
{
    /**
     * The `expires_at` bounds the claim statements match, for the expiry the
     * command selected: from the start of its second to one second later. This
     * covers truncated, kept and rounded fractions, while a rotation, which
     * moves the expiry by far more, never matches.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} [expires_from, expires_until]
     */
    public static function expiryWindow(\DateTimeImmutable $selected): array
    {
        $selected = $selected->setTimezone(new \DateTimeZone('UTC'));
        $from = $selected->setTime(
            (int) $selected->format('G'),
            (int) $selected->format('i'),
            (int) $selected->format('s'),
        );

        return [$from, $from->modify('+1 second')];
    }

    /**
     * Bindings: claimed_at, claim_token, public_id, expires_from, expires_until
     * ({@see expiryWindow()} of the selected expiry), lease_cutoff
     * (claimed_at - lease). Win when rowCount() === 1.
     */
    public static function claim(string $table = 'api_keys', string $publicIdColumn = 'public_id'): string
    {
        $statement = <<<'SQL'
            UPDATE {table}
            SET expiry_notice_claimed_at = ?, expiry_notice_claim_token = ?
            WHERE {public_id} = ?
              AND expires_at >= ? AND expires_at <= ?
              AND revoked_at IS NULL
              AND expiry_notified_at IS NULL
              AND (
                  expiry_notice_claimed_at IS NULL
                  OR expiry_notice_claimed_at < ?
              )
            SQL;

        return self::withIdentifiers($statement, $table, $publicIdColumn);
    }

    /**
     * Bindings: notified_at, public_id, expires_from, expires_until, claim_token.
     * rowCount() === 0 means the claim was lost: nothing was stamped.
     */
    public static function markNotified(string $table = 'api_keys', string $publicIdColumn = 'public_id'): string
    {
        $statement = <<<'SQL'
            UPDATE {table}
            SET expiry_notified_at = ?, expiry_notice_claimed_at = NULL, expiry_notice_claim_token = NULL
            WHERE {public_id} = ?
              AND expires_at >= ? AND expires_at <= ?
              AND expiry_notice_claim_token = ?
              AND expiry_notified_at IS NULL
            SQL;

        return self::withIdentifiers($statement, $table, $publicIdColumn);
    }

    /**
     * Bindings: public_id, expires_from, expires_until, claim_token. A rotation
     * during the send leaves the claim in place until its lease expires.
     */
    public static function release(string $table = 'api_keys', string $publicIdColumn = 'public_id'): string
    {
        $statement = <<<'SQL'
            UPDATE {table}
            SET expiry_notice_claimed_at = NULL, expiry_notice_claim_token = NULL
            WHERE {public_id} = ?
              AND expires_at >= ? AND expires_at <= ?
              AND expiry_notice_claim_token = ?
              AND expiry_notified_at IS NULL
            SQL;

        return self::withIdentifiers($statement, $table, $publicIdColumn);
    }

    /**
     * Bindings can only represent values. Accept portable identifiers for
     * the table (including any prefix) and the immutable public ID column.
     */
    private static function withIdentifiers(string $statement, string $table, string $publicIdColumn): string
    {
        foreach ([$table, $publicIdColumn] as $identifier) {
            if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $identifier) !== 1) {
                throw new \InvalidArgumentException('Expiry notice SQL requires simple lowercase table and column identifiers.');
            }
        }

        return strtr($statement, ['{table}' => $table, '{public_id}' => $publicIdColumn]);
    }
}
