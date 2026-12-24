<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\LifetimePolicyContract;

/**
 * @api Enforces a {@see LifetimePolicyContract} where the package does not write the row.
 *
 * Issuance is product-owned ({@see TokenCodecService::issue()} persists nothing), so the
 * product calls this before inserting a new key; {@see RotationService} calls it
 * on rotate. One message for both paths keeps the refusal uniform.
 */
final class LifetimeAssertionService
{
    /**
     * @throws \InvalidArgumentException when `$expiresAt` is not in the future, or the
     *                                   policy refuses it (including a missing
     *                                   expiry under a policy)
     */
    public static function assertAllows(LifetimePolicyContract $policy, ?\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): void
    {
        if ($expiresAt !== null && $expiresAt <= $now) {
            throw new \InvalidArgumentException('The API key expiry must be in the future.');
        }

        if (! $policy->allowsExpiry($expiresAt, $now)) {
            throw new \InvalidArgumentException('The API key expiry exceeds the lifetime policy.');
        }
    }
}
