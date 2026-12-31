<?php

declare(strict_types=1);

use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * OAuth grants are `api_keys` rows, so a grant store that writes an mcp-oauth
 * reason must produce a value `ApiKeyRecordContract::revocationReason()` can
 * read. mcp-oauth is not a dependency of this package: the list below is a copy
 * of `Qiick\McpOAuth\Enums\RevocationReasonEnum` (laravel-mcp-oauth
 * `src/Enums/RevocationReasonEnum.php`, 2026-12-31). A new mcp-oauth case
 * extends this list and the enum in the same release.
 */
it('is a superset of the mcp-oauth revocation reasons', function (): void {
    $mcpOAuthRevocationReasons = [
        'user', 'admin', 'reuse', 'reconsent', 'owner', 'client', 'expired', 'security',
        'signed_out_everywhere', 'two_factor_reset', 'two_factor_disabled', 'sessions_revoked', 'admin_grant',
    ];

    foreach ($mcpOAuthRevocationReasons as $mcpOAuthRevocationReason) {
        expect(ApiKeyRevocationReasonEnum::tryFrom($mcpOAuthRevocationReason))->not->toBeNull();
    }
});

it('pins every stored revocation reason value', function (): void {
    expect(array_map(static fn (ApiKeyRevocationReasonEnum $reason): string => $reason->value, ApiKeyRevocationReasonEnum::cases()))
        ->toBe([
            'user', 'admin', 'owner', 'exposure', 'policy', 'reuse', 'reconsent', 'system', 'client', 'expired', 'security',
            'signed_out_everywhere', 'two_factor_reset', 'two_factor_disabled', 'sessions_revoked', 'admin_grant',
        ]);
});
