<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Enums;

/**
 * @api Why a key (or grant row) was revoked.
 *
 * Superset of `qiick/laravel-mcp-oauth`'s `RevocationReasonEnum`: OAuth grants
 * are `api_keys` rows, so one `revocation_reason` column carries either
 * package's value and `ApiKeyRecordContract::revocationReason()` can read both.
 * `tests/Unit/RevocationReasonSupersetTest.php` pins the mcp-oauth values.
 * Products must not invent reasons without a package release.
 */
enum ApiKeyRevocationReasonEnum: string
{
    case User = 'user';
    case Admin = 'admin';
    case Owner = 'owner';
    case Exposure = 'exposure';
    case Policy = 'policy';
    case Reuse = 'reuse';
    case Reconsent = 'reconsent';
    case System = 'system';

    /** The OAuth client revoked its refresh token (RFC 7009). */
    case Client = 'client';

    /** The installation reached its absolute grant age. */
    case Expired = 'expired';

    /** An automatic revocation for a security reason other than reuse or exposure. */
    case Security = 'security';

    /** The person signed out of every session. */
    case SignedOutEverywhere = 'signed_out_everywhere';

    /** An operator reset the person's two-factor authentication. */
    case TwoFactorReset = 'two_factor_reset';

    /** The person turned two-factor authentication off. */
    case TwoFactorDisabled = 'two_factor_disabled';

    /** The person's sessions were revoked. */
    case SessionsRevoked = 'sessions_revoked';

    /** An administrator revoked the grant. */
    case AdminGrant = 'admin_grant';
}
