<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;

/**
 * A product export adapter over the reference schema. Unlike erasure, which
 * acts on the snapshot, export reads ownership from the current rows.
 */
final class ReferenceExportRepository implements ApiKeyExportRepositoryContract
{
    public function exportForUser(
        #[\SensitiveParameter] string $userId,
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] array $publicIds,
        #[\SensitiveParameter] ?string $organisationId = null,
    ): array {
        $subjectPublicIds = [$userPublicId, ...$publicIds];
        // One read decides ownership on the current rows: a key UUID from the
        // snapshot does not make a reassigned key the subject's.
        $credentials = DB::connection('api_keys_erasure')->table('api_keys')
            ->where(fn ($query) => $query->whereIn('owner_principal_id', $subjectPublicIds)
                ->orWhere('created_by', $userId)
                ->orWhere('revoked_by', $userId))
            ->when($organisationId !== null, fn ($query) => $query->where('organisation_id', $organisationId))
            ->orderBy('id')
            ->get()
            ->map(static fn (object $row): array => (array) $row);
        [$owned, $attributed] = $credentials->partition(
            static fn (array $row): bool => in_array($row['owner_principal_id'], $subjectPublicIds, true),
        );

        return [
            'owned' => $owned->values()->all(),
            'attributed' => $attributed->values()->all(),
        ];
    }
}
