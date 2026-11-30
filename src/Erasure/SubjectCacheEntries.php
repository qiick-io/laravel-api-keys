<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Erasure;

use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\LegacyCutoff;
use Qiick\ApiKeys\RateLimitDecision;

/**
 * @internal The package cache entries one person's credentials own.
 *
 * The eraser forgets them. The exporter only names their stores: it never
 * reads the cache (these entries are short-lived and excluded from export).
 */
final class SubjectCacheEntries
{
    /**
     * The attempt store is `api-keys.cache_store` (or the default store); the
     * legacy-format warning markers live on the default store. Both stores are
     * always listed, so an empty result still names them.
     *
     * @param  array<string, int|string>  $keyIdsByPublicId  Credential UUID => internal key ID.
     * @param  list<string>  $publicIds  Trusted principal and key UUIDs.
     * @return array<string, list<string>> Store => cache keys.
     */
    public static function byStore(#[\SensitiveParameter] array $keyIdsByPublicId, #[\SensitiveParameter] array $publicIds): array
    {
        $defaultStore = Cache::getDefaultDriver();
        $configuredStore = config('api-keys.cache_store');
        $attemptStore = is_string($configuredStore) ? $configuredStore : $defaultStore;
        $keysByStore = [$attemptStore => [], $defaultStore => []];

        foreach ($keyIdsByPublicId as $keyId) {
            foreach (['', RateLimitDecision::DAY_BUCKET_SUFFIX, RateLimitDecision::MONTH_BUCKET_SUFFIX] as $suffix) {
                $bucket = RateLimitDecision::API_KEY_BUCKET_PREFIX.$keyId.$suffix;
                $keysByStore[$attemptStore][] = $bucket;
                $keysByStore[$attemptStore][] = $bucket.':timer';
            }
        }

        $legacyCutoff = LegacyCutoff::parse(config('api-keys.legacy.accept_until'));

        if ($legacyCutoff !== null) {
            foreach (array_unique([...array_keys($keyIdsByPublicId), ...$publicIds]) as $publicId) {
                $marker = LegacyCutoff::warningKey($publicId, $legacyCutoff);
                $keysByStore[$defaultStore][] = $marker;
                $keysByStore[$defaultStore][] = LegacyCutoff::BETA_WARNING_KEY_PREFIX.substr($marker, strlen(LegacyCutoff::WARNING_KEY_PREFIX));
            }
        }

        return $keysByStore;
    }
}
