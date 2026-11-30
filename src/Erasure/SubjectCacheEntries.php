<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Erasure;

use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\LegacyCutoff;
use Qiick\ApiKeys\RateLimitDecision;

/**
 * @internal The package cache entries one person's credentials own.
 *
 * The eraser forgets them and the exporter reads them, so both cover the same
 * stores and keys (fleet F37: the export mirrors the erasure).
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
     * @return array<string, array<string, array{publicId: string, entry: string}>> Store => cache key => what it holds.
     */
    public static function byStore(#[\SensitiveParameter] array $keyIdsByPublicId, #[\SensitiveParameter] array $publicIds): array
    {
        $defaultStore = Cache::getDefaultDriver();
        $configuredStore = config('api-keys.cache_store');
        $attemptStore = is_string($configuredStore) ? $configuredStore : $defaultStore;
        $entriesByStore = [$attemptStore => [], $defaultStore => []];
        // Bucket suffix => the rolling window it counts.
        $attemptWindows = ['' => 'minute', RateLimitDecision::DAY_BUCKET_SUFFIX => 'day', RateLimitDecision::MONTH_BUCKET_SUFFIX => 'month'];

        foreach ($keyIdsByPublicId as $publicId => $keyId) {
            foreach ($attemptWindows as $suffix => $window) {
                $bucket = RateLimitDecision::API_KEY_BUCKET_PREFIX.$keyId.$suffix;
                $entriesByStore[$attemptStore][$bucket] = ['publicId' => $publicId, 'entry' => 'attempts_'.$window];
                $entriesByStore[$attemptStore][$bucket.':timer'] = ['publicId' => $publicId, 'entry' => 'attempts_'.$window.'_resets_at'];
            }
        }

        $legacyCutoff = LegacyCutoff::parse(config('api-keys.legacy.accept_until'));

        if ($legacyCutoff !== null) {
            foreach ([...array_keys($keyIdsByPublicId), ...$publicIds] as $publicId) {
                $marker = LegacyCutoff::warningKey($publicId, $legacyCutoff);
                $entriesByStore[$defaultStore][$marker] = ['publicId' => $publicId, 'entry' => 'legacy_format_warning'];
                $betaMarker = LegacyCutoff::BETA_WARNING_KEY_PREFIX.substr($marker, strlen(LegacyCutoff::WARNING_KEY_PREFIX));
                $entriesByStore[$defaultStore][$betaMarker] = ['publicId' => $publicId, 'entry' => 'legacy_format_warning'];
            }
        }

        return $entriesByStore;
    }
}
