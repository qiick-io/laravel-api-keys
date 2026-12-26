<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Erasure;

use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\RateLimitDecisionData;

/**
 * @internal The package cache entries one person's credentials own.
 *
 * The eraser forgets them. The exporter only names their stores: it never
 * reads the cache (these entries are short-lived and excluded from export).
 */
final class SubjectCacheService
{
    /**
     * The counters and the legacy-format warning markers live on
     * `api-keys.cache_store` (or the default store). The default store can still
     * hold entries written before a dedicated store was configured. Both stores
     * are always listed, so an empty result still names them.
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

        // Up to 1.0.0-rc.8 the internal ID named the counters, and a month window outlives the upgrade.
        foreach (array_unique([...array_keys($keyIdsByPublicId), ...array_values($keyIdsByPublicId)]) as $bucketId) {
            foreach (['', RateLimitDecisionData::DAY_BUCKET_SUFFIX, RateLimitDecisionData::MONTH_BUCKET_SUFFIX, RateLimitDecisionData::FIRST_USE_BUCKET_SUFFIX] as $suffix) {
                $bucket = RateLimitDecisionData::API_KEY_BUCKET_PREFIX.$bucketId.$suffix;

                foreach (array_keys($keysByStore) as $store) {
                    $keysByStore[$store][] = $bucket;
                    $keysByStore[$store][] = $bucket.':timer';
                }
            }
        }

        $legacyCutoff = LegacyCutoffService::parse(config('api-keys.legacy.accept_until'));

        if ($legacyCutoff !== null) {
            foreach (array_unique([...array_keys($keyIdsByPublicId), ...$publicIds]) as $publicId) {
                $marker = LegacyCutoffService::warningKey($publicId, $legacyCutoff);

                foreach (array_keys($keysByStore) as $store) {
                    $keysByStore[$store][] = $marker;
                    $keysByStore[$store][] = LegacyCutoffService::BETA_WARNING_KEY_PREFIX.substr($marker, strlen(LegacyCutoffService::WARNING_KEY_PREFIX));
                }
            }
        }

        return $keysByStore;
    }
}
