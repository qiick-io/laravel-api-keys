<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;

/**
 * A product export adapter over the reference schema. It matches credentials
 * exactly as ReferenceErasureRepository does.
 */
final class ReferenceExportRepository implements ApiKeyExportRepositoryContract
{
    public function exportForUser(
        #[\SensitiveParameter] string $userId,
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] array $publicIds,
    ): array {
        $connection = DB::connection('api_keys_erasure');
        $owned = $connection->table('api_keys')
            ->whereIn('owner_principal_id', [$userPublicId, ...$publicIds])
            ->orWhereIn('public_id', $publicIds)
            ->orderBy('id')
            ->get();
        $attributed = $connection->table('api_keys')
            ->whereNotIn('id', $owned->pluck('id')->all())
            ->where(fn ($query) => $query->where('created_by', $userId)->orWhere('revoked_by', $userId))
            ->orderBy('id')
            ->get();

        return [
            'owned' => $owned->map(static fn (object $row): array => (array) $row)->values()->all(),
            'attributed' => $attributed->map(static fn (object $row): array => (array) $row)->values()->all(),
        ];
    }
}
