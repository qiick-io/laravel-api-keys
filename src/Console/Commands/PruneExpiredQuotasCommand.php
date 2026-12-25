<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Console\Commands;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository as LaravelCacheRepository;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Qiick\ApiKeys\BackingCacheStoresService;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use ReflectionProperty;

/**
 * @api Deletes the expired rows of a database quota store.
 *
 * Laravel's database cache deletes an expired row only when the same key is read
 * again, so the windows of a client that never returns would stay for ever. Every
 * expired row of the table goes, whoever wrote it: the cache can no longer read it.
 * Other stores expire entries themselves. The package schedules this command
 * hourly unless `api-keys.quotas.schedule` is false.
 */
final class PruneExpiredQuotasCommand extends Command
{
    /** Keeps each delete, and the row locks it takes, short. */
    private const int ROWS_PER_CHUNK = 1_000; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** A request that reopens an expired window can deadlock with the delete. */
    private const int DELETE_ATTEMPTS = 5; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    protected $signature = 'api-keys:prune-quotas {--dry-run : Count the expired rows without deleting them}';

    protected $description = 'Delete expired quota and failed-attempt rows from a database cache store';

    public function handle(AttemptLimiterContract $limiter, BackingCacheStoresService $backingCacheStores): int
    {
        $rows = 0;

        if ($limiter instanceof CacheAttemptLimiterService) {
            $repository = $limiter->cacheRepository();
            $storeName = ($repository instanceof LaravelCacheRepository ? $repository->getName() : null) ?? 'unnamed';

            foreach ($backingCacheStores->leaves($repository->getStore(), $storeName) as [$store]) {
                if ($store instanceof DatabaseStore) {
                    $rows += $this->prune($store);
                }
            }
        }

        $this->info($this->option('dry-run') ? "Expired quota rows to delete: {$rows}" : "Expired quota rows deleted: {$rows}");

        return self::SUCCESS;
    }

    private function prune(DatabaseStore $store): int
    {
        $connection = $store->getConnection();
        /** @var string $table */
        $table = new ReflectionProperty(DatabaseStore::class, 'table')->getValue($store);
        // Fixed for the whole run, so rows that expire meanwhile cannot keep it going.
        $now = Carbon::now()->getTimestamp();
        // A replica could still list rows that are already deleted.
        $expiredRows = static fn (): Builder => $connection->table($table)->useWritePdo()->where('expiration', '<=', $now);

        if ($this->option('dry-run')) {
            return $expiredRows()->count();
        }

        $deleted = 0;

        do {
            $keys = $expiredRows()->limit(self::ROWS_PER_CHUNK)->pluck('key');
            // The expiry is checked again: a request can have opened a new window on the same row.
            /** @var int $deletedInChunk Laravel 12's connection contract returns mixed. */
            $deletedInChunk = $connection->transaction(static fn (): int => $expiredRows()->whereIn('key', $keys)->delete(), self::DELETE_ATTEMPTS);
            $deleted += $deletedInChunk;
        } while ($keys->count() === self::ROWS_PER_CHUNK);

        return $deleted;
    }
}
