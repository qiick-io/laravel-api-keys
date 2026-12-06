<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Decides whether last_used_* should be written for this request.
 */
final class ApiKeyUsageService
{
    /** Write `last_used_*` at most once a minute per key, unless the IP changes. */
    public const int DEFAULT_THROTTLE_SECONDS = 60; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function shouldRecord(
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $lastUsedAt,
        ?string $lastUsedIp,
        ?string $currentIp,
        int $throttleSeconds = self::DEFAULT_THROTTLE_SECONDS,
        bool $bypassThrottleOnIpChange = true,
    ): bool {
        if ($lastUsedAt === null) {
            return true;
        }

        if (
            $bypassThrottleOnIpChange
            && $currentIp !== null
            && $currentIp !== $lastUsedIp
        ) {
            return true;
        }

        return ($now->getTimestamp() - $lastUsedAt->getTimestamp()) >= $throttleSeconds;
    }
}
