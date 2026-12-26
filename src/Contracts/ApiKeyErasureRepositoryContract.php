<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Illuminate\Database\Connection;

/**
 * @api Product-owned persistence for API key erasure. Bind it only where the
 * product's erasure orchestrator uses it. Authentication keeps its own contract.
 */
interface ApiKeyErasureRepositoryContract
{
    /** The eraser opens a transaction or savepoint on this exact connection. */
    public function connection(): Connection;

    /**
     * Read the original owned key UUID-to-internal-ID map from the current
     * encrypted erasure request for this subject. Return an empty map when
     * there is no snapshot. Its IDs address cache entries only, including on
     * a retry after rows were deleted or anonymised.
     * A scoped run uses the matching organisation's snapshot only.
     *
     * @return array<string, int|string>
     */
    public function keyIdsFromSnapshot(
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] ?string $organisationId = null,
    ): array;

    /**
     * Delete or anonymise owned credentials and scrub the subject's attribution
     * on other keys. Dry runs are read-only and predict the same counts.
     *
     * Select rows only through ownership, trusted key UUIDs or creator and
     * revoker references. Clear personal columns on owned keys kept as
     * tombstones. On keys owned by someone else, clear matching creator and
     * revoker references and the subject's own revocation note. Adapters that
     * implement ApiKeyLinkedTextErasureRepositoryContract may also redact
     * whole-token, case-insensitive matches of the subject's public UUIDs,
     * verified emails and recorded IPs in the linked rows' text and metadata.
     * Preserve other content. Return the identifiers of live owned
     * credentials before deletion or unlinking. Do not emit model events or
     * identifying diagnostics.
     * Apply the exact organisation filter to all owned and third-party rows
     * before selecting or changing them. Null includes linked rows across
     * all organisations.
     * Anonymisation must revoke the key and clear its ceiling FK so Access can
     * later erase the ceiling principal.
     *
     * @param  list<string>  $publicIds  Trusted snapshot of principal and key UUIDs.
     * @param  list<string>  $identifiers  Verified email addresses and recorded IP addresses. Ignore other non-empty strings. The eraser supplies an empty list to adapters that have yet to opt in.
     * @return array{deleted: int, anonymised: int, keyIdsByPublicId: array<string, int|string>}
     */
    public function eraseForUser(
        string $userId,
        string $userPublicId,
        string $mode,
        array $publicIds,
        array $identifiers,
        bool $isDryRun,
        ?string $organisationId = null,
    ): array;
}
