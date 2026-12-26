<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\MemoizedStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Contracts\Cache\Store;
use ReflectionProperty;

use function Illuminate\Support\enum_value;

/** @internal Finds the cache stores that hold the data behind failover and memoized stores. */
final class BackingCacheStoresService
{
    /**
     * The stores that hold the data, behind any failover or memoized store.
     *
     * @param  list<Store>  $wrappingStores
     * @return list<array{Store, string}>
     *
     * @throws \RuntimeException when the store definitions form a cycle or name no store
     */
    public function leaves(Store $store, string $storeName, array $wrappingStores = []): array
    {
        $backingStores = $this->backingStores($store, $storeName, $wrappingStores);

        if ($backingStores === []) {
            return [[$store, $storeName]];
        }

        $leafStores = [];

        foreach ($backingStores as [$backingStore, $backingStoreName]) {
            array_push($leafStores, ...$this->leaves($backingStore, $backingStoreName, [...$wrappingStores, $store]));
        }

        return $leafStores;
    }

    /**
     * The stores directly behind a failover or memoized store; none for any other store.
     *
     * @param  list<Store>  $wrappingStores
     * @return list<array{Store, string}>
     *
     * @throws \RuntimeException when the store definitions form a cycle or name no store
     */
    private function backingStores(Store $store, string $storeName, array $wrappingStores): array
    {
        if (! $store instanceof FailoverStore && ! $store instanceof MemoizedStore) {
            return [];
        }

        if (in_array($store, $wrappingStores, true)) {
            throw new \RuntimeException("The quota cache stores form a cycle at {$storeName}. Remove the cycle from the cache store definitions.");
        }

        // Laravel 12 and 13 have no accessors for the resolved backing stores.
        if ($store instanceof MemoizedStore) {
            /** @var LaravelCacheRepository $backingRepository */
            $backingRepository = new ReflectionProperty(MemoizedStore::class, 'repository')->getValue($store);

            return [[$backingRepository->getStore(), $backingRepository->getName() ?? $storeName]];
        }

        /** @var CacheManager $manager */
        $manager = new ReflectionProperty(FailoverStore::class, 'cache')->getValue($store);
        /** @var array<array-key, mixed> $backingStoreNames */
        $backingStoreNames = new ReflectionProperty(FailoverStore::class, 'stores')->getValue($store);

        if ($backingStoreNames === []) {
            throw new \RuntimeException("The {$storeName} cache store has no backing stores. Configure its stores in cache.stores.");
        }

        $backingStores = [];

        foreach ($backingStoreNames as $backingStoreName) {
            $name = enum_value($backingStoreName);

            if (! is_string($name) && ! is_int($name)) {
                throw new \RuntimeException("The {$storeName} cache store must list named backing stores in cache.stores.");
            }

            $name = (string) $name;
            $backingStores[] = [$manager->store($name)->getStore(), $name];
        }

        return $backingStores;
    }
}
