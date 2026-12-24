<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;

/**
 * @api Durable claim store via Laravel's cache, so each legacy-format warning is sent once per key and cut-off.
 *
 * It uses `api-keys.cache_store` like the quotas, so one dedicated store keeps
 * both across `cache:clear`.
 *
 * The lease is a cache lock: `lock()` acquires atomically on every
 * lock-capable store and releases only for its owner token, so a late worker
 * cannot free a lease another worker took over. A permanent "sent" marker
 * sits next to it. The cache must be shared by all workers and must not be
 * flushed or evicted (a lost marker means one repeat warning, never a lost one).
 */
final class CacheLegacyFormatWarningGateService implements LegacyFormatWarningGateContract
{
    public function claim(string $idempotencyKey, int $leaseSeconds): ?string
    {
        $lease = $this->locks()->lock($this->leaseKey($idempotencyKey), $leaseSeconds);

        if (! $lease->get()) {
            return null;
        }

        // Checked under the lease: a worker that just marked it sent has released by now.
        if ($this->store()->has($idempotencyKey)) {
            $lease->release();

            return null;
        }

        return $lease->owner();
    }

    public function release(string $idempotencyKey, string $ownerToken): void
    {
        $this->locks()->restoreLock($this->leaseKey($idempotencyKey), $ownerToken)->release();
    }

    public function markSent(string $idempotencyKey, string $ownerToken): void
    {
        $this->store()->forever($idempotencyKey, 'sent');
        $this->release($idempotencyKey, $ownerToken);
    }

    private function store(): Repository
    {
        $configuredStore = config('api-keys.cache_store');

        return Cache::store(is_string($configuredStore) ? $configuredStore : null);
    }

    private function locks(): LockProvider
    {
        $store = $this->store()->getStore();

        return $store instanceof LockProvider
            ? $store
            : throw new \RuntimeException('The legacy-format warning gate needs a cache store with locks. Set api-keys.cache_store.');
    }

    private function leaseKey(string $idempotencyKey): string
    {
        return $idempotencyKey.LegacyCutoffService::WARNING_LEASE_SUFFIX;
    }
}
