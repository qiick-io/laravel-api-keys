<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

/**
 * @api Product-owned reads for the GDPR export (`ApiKeysExporter`). Implemented
 * by the app: bind it where the product's export orchestrator uses it, usually
 * on the same adapter as `ApiKeyErasureRepositoryContract`.
 */
interface ApiKeyExportRepositoryContract
{
    /**
     * Read the subject's credentials in one consistent read (one query, or
     * one repeatable-read transaction), without writing, locking or emitting
     * model events.
     *
     * `owned` holds the credentials the subject owns now: by the row's current
     * owner principal (one of the subject's principal IDs) or a direct owner
     * column. A key UUID in the snapshot does not make a key the subject's: a
     * key can change owner after the snapshot. `attributed` holds other
     * owners' keys whose `created_by` or `revoked_by` is the subject. The
     * exporter also re-checks `owner_principal_id` and treats a row owned by
     * another principal as attributed. Each row is the stored `api_keys` row as an
     * array (cast a query builder `stdClass` with `(array)`), with at least
     * `public_id`, `created_by` and `revoked_by`. The exporter picks the
     * columns it returns, so extra product columns and secrets never leave.
     * Include `organisation_id` in scoped reads and constrain both sets by
     * that exact row column. Null as a filter means a full subject export.
     *
     * @param  list<string>  $publicIds  Trusted snapshot of principal and key UUIDs.
     * @return array{owned: list<array<string, mixed>>, attributed: list<array<string, mixed>>}
     */
    public function exportForUser(
        #[\SensitiveParameter] string $userId,
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] array $publicIds,
        #[\SensitiveParameter] ?string $organisationId = null,
    ): array;
}
