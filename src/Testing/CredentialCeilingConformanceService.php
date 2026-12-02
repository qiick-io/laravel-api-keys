<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @api Proves the ceiling contract against a product's migrated schema and
 * real API key request path using disposable fixtures and reversible writes.
 */
final class CredentialCeilingConformanceService
{
    use EnsuresTestingEnvironmentTrait;

    /**
     * The request must target an existing operation the linked ceiling and
     * owner allow. Use a fresh request and the same writer connection in all
     * callbacks. Revocation callbacks must leave the fixture key itself active.
     *
     * @param  Closure(?string): int  $requestStatus  Send the same key to the operation in the given boundary.
     * @param  Closure(): void  $revokeCeiling  Revoke the grant used by the fixture request.
     * @param  Closure(): void  $revokeOwner  Revoke or deactivate the human owner through the product policy.
     *
     * @throws RuntimeException when the schema or request outcomes do not conform
     */
    public function assertConforms(
        Connection $connection,
        string $keyPublicId,
        string $otherCeilingPrincipalId,
        Closure $requestStatus,
        Closure $revokeCeiling,
        Closure $revokeOwner,
        string $table = 'api_keys',
        string $publicIdColumn = 'public_id',
    ): void {
        self::ensureTestingEnvironment();
        $this->assertRestrictiveForeignKey($connection, $table);
        $fixtureKey = $connection->table($table)->where($publicIdColumn, $keyPublicId)->useWritePdo();
        $keyBinding = (clone $fixtureKey)->first(['organisation_id', 'ceiling_principal_id']);
        $organisationId = $keyBinding->organisation_id ?? null;
        $otherOrganisationId = $connection->table('principals')->useWritePdo()
            ->where('id', $otherCeilingPrincipalId)->where('type', 'ceiling')->value('organisation_id');

        if ($keyBinding === null || ! is_string($keyBinding->ceiling_principal_id)
            || ($organisationId !== null && ! is_string($organisationId))
            || ! is_string($otherOrganisationId) || $organisationId === $otherOrganisationId) {
            throw new RuntimeException('The conformance fixture needs a bound key and a ceiling in another organisation.');
        }

        $this->rollBackAfter($connection, function () use ($requestStatus, $organisationId, $otherOrganisationId): void {
            $status = $requestStatus($organisationId);

            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('The conformance fixture must first authorize the request.');
            }

            if ($requestStatus($otherOrganisationId) !== 401) {
                throw new RuntimeException('The API key must be refused in a different request boundary.');
            }
        });

        $isRejectedByForeignKey = false;

        try {
            $this->rollBackAfter($connection, fn () => $fixtureKey->update(['ceiling_principal_id' => (string) Str::uuid()]));
        } catch (QueryException $exception) {
            $isRejectedByForeignKey = in_array($exception->errorInfo[0] ?? null, ['23000', '23503'], true);
        }

        if (! $isRejectedByForeignKey) {
            throw new RuntimeException('The database must reject a reference to a nonexistent ceiling principal.');
        }

        $this->rollBackAfter($connection, function () use ($fixtureKey, $requestStatus, $organisationId): void {
            $fixtureKey->update(['ceiling_principal_id' => null]);

            if ($requestStatus($organisationId) !== 401) {
                throw new RuntimeException('The API key must be refused when its ceiling binding is missing.');
            }
        });

        $this->rollBackAfter($connection, function () use ($fixtureKey, $otherCeilingPrincipalId, $requestStatus, $organisationId): void {
            $fixtureKey->update(['ceiling_principal_id' => $otherCeilingPrincipalId]);
            $this->assertDenied($requestStatus($organisationId), 'The API key must be refused when the ceiling belongs to another organisation.');
        });

        $this->rollBackAfter($connection, function () use ($revokeCeiling, $requestStatus, $organisationId): void {
            $revokeCeiling();
            $this->assertDenied($requestStatus($organisationId), 'The API key must be refused after revoking its ceiling grant.');
        });

        $this->rollBackAfter($connection, function () use ($revokeOwner, $requestStatus, $organisationId): void {
            $revokeOwner();
            $this->assertDenied($requestStatus($organisationId), 'The API key must be refused after revoking its owner.');
        });
    }

    private function assertRestrictiveForeignKey(Connection $connection, string $table): void
    {
        foreach ($connection->getSchemaBuilder()->getForeignKeys($table) as $foreignKey) {
            if (is_array($foreignKey) && ($foreignKey['columns'] ?? null) === ['ceiling_principal_id']
                && ($foreignKey['foreign_table'] ?? null) === 'principals'
                && ($foreignKey['foreign_columns'] ?? null) === ['id']
                && ($foreignKey['on_delete'] ?? null) === 'restrict') {
                return;
            }
        }

        throw new RuntimeException('The API key table needs a restrictive foreign key from ceiling_principal_id to principals.id.');
    }

    private function assertDenied(int $status, string $message): void
    {
        if ($status !== 401 && $status !== 403) {
            throw new RuntimeException($message);
        }
    }

    /** Each scenario starts from the same authorized baseline, even after an assertion or SQL error. */
    private function rollBackAfter(Connection $connection, Closure $scenario): void
    {
        $transactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $scenario();
        } finally {
            $connection->rollBack($transactionLevel);
        }
    }
}
