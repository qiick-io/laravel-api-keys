<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\KeyRestrictionsData;

/**
 * @api Product-owned key row as seen by the authenticator (no Eloquent coupling).
 */
interface ApiKeyRecordContract
{
    /**
     * Internal persistence id. Prefer {@see publicId()} outside the database.
     */
    public function id(): string|int;

    /**
     * Public UUID used on the wire and in audit (`api_key_id`).
     */
    public function publicId(): string;

    public function keyPrefix(): string;

    public function keyHash(): string;

    /**
     * Issuance shape: 0 legacy, 1 canonical, 2 checksum. Unknown → fail closed.
     */
    public function tokenVersion(): int;

    /**
     * Algorithm of the current digest. The verifier checks it against the tag.
     */
    public function hashAlgorithm(): string;

    public function previousKeyPrefix(): ?string;

    public function previousKeyHash(): ?string;

    public function previousKeyValidUntil(): ?\DateTimeImmutable;

    public function credentialKind(): CredentialKindEnum;

    /** Lowercase UUID of the key's exact boundary, or null for installation scope. */
    public function organisationId(): ?string;

    /** ID of the dedicated Access ceiling principal linked at issuance. */
    public function ceilingPrincipalId(): ?string;

    /** Product display name used by expiry and legacy-format notices. */
    public function name(): string;

    /** Optional display detail for product-defined notifications. */
    public function description(): ?string;

    /**
     * The `scopes` column as stored: the JSON string (or null), for example
     * `$this->getRawOriginal('scopes')`. Never read it through Laravel's `array`
     * or `json` cast: those turn JSON that does not decode into null. The
     * authenticator decodes it and denies the key, with a report, when it does not
     * decode. A decoded array is still accepted.
     */
    public function rawScopes(): mixed;

    /**
     * The `ip_allowlist` column as stored (see {@see rawScopes()}). Null means
     * "allow every IP", so a cast that turns a corrupted value into null would
     * fail open.
     */
    public function rawIpAllowlist(): mixed;

    /**
     * The `restrictions` column as stored (see {@see rawScopes()}), parsed by
     * {@see KeyRestrictionsData}. Null means "unrestricted", so a cast that turns a
     * corrupted value into null would fail open.
     */
    public function rawRestrictions(): mixed;

    public function rateLimitPerMinute(): ?int;

    public function rateLimitPerDay(): ?int;

    public function rateLimitPerMonth(): ?int;

    public function expiresAt(): ?\DateTimeImmutable;

    public function expiryNotifiedAt(): ?\DateTimeImmutable;

    /**
     * Lease timestamp for an in-flight expiry notice claim; null when idle.
     */
    public function expiryNoticeClaimedAt(): ?\DateTimeImmutable;

    public function revokedAt(): ?\DateTimeImmutable;

    public function revokedByIdentifier(): string|int|null;

    public function revocationReason(): ?ApiKeyRevocationReasonEnum;

    public function exposedAt(): ?\DateTimeImmutable;

    public function ownerIdentifier(): string|int|null;

    public function createdByIdentifier(): string|int|null;

    public function lastUsedAt(): ?\DateTimeImmutable;

    public function lastUsedIp(): ?string;

    public function lastUsedUserAgent(): ?string;
}
