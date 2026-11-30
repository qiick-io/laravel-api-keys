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
     * Read the subject's credentials, matched exactly as `eraseForUser()`
     * matches them, without writing, locking or emitting model events.
     *
     * `owned` holds the credentials the eraser deletes or anonymises: owned
     * through the principal directory, the trusted public IDs, or a direct
     * owner column. `attributed` holds other owners' keys whose `created_by` or
     * `revoked_by` is the subject. Each row is the stored `api_keys` row as an
     * array (cast a query builder `stdClass` with `(array)`), with at least
     * `id`, `public_id`, `created_by` and `revoked_by`. The exporter picks the
     * columns it returns, so extra product columns and secrets never leave.
     *
     * @param  list<string>  $publicIds  Trusted snapshot of principal and key UUIDs.
     * @return array{owned: list<array<string, mixed>>, attributed: list<array<string, mixed>>}
     */
    public function exportForUser(
        #[\SensitiveParameter] string $userId,
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] array $publicIds,
    ): array;
}
