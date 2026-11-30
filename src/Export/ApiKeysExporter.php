<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Export;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;
use Qiick\ApiKeys\Erasure\OrganisationScopeUnsupportedException;
use Qiick\ApiKeys\Erasure\SubjectCacheEntries;
use RuntimeException;
use Throwable;

/**
 * @api GDPR Art. 15 / 20 export of one person's data held by this package (fleet F37).
 *
 * It mirrors `ApiKeysEraser`: the same arguments, the same matching, and the
 * same store names as the eraser's `ErasureReport`. It writes nothing, logs
 * nothing and dispatches nothing. Full rows only for credentials the person
 * owns, split into a `provided` row (what they set) and an `observed` row
 * (what the package recorded); another owner's key they created or revoked
 * is an `observed` reference. Internal
 * security digests (token hashes, the claim token) and internal IDs are left
 * out entirely: the person never set them. Timestamps are RFC 3339 UTC.
 */
final class ApiKeysExporter
{
    /** Data the person gave: portable (Art. 20) and accessible (Art. 15). */
    public const string PROVIDED = 'provided';

    /** Data the package observed: accessible (Art. 15) only. */
    public const string OBSERVED = 'observed';

    public function __construct(private readonly ApiKeyExportRepositoryContract $repository) {}

    /**
     * @param  list<string>  $publicIds  Trusted snapshot of principal and key UUIDs, as for the eraser.
     * @return array<string, array{basis: 'provided'|'observed', rows: list<array<string, scalar|null>>}> Store => rows.
     *
     * @throws InvalidArgumentException when a public ID is not a UUID
     * @throws OrganisationScopeUnsupportedException when an organisation is given: the schema has no organisation column
     * @throws RuntimeException when the database or cache read fails; the message carries no personal data
     */
    public function export(
        #[\SensitiveParameter] string $userId,
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] array $publicIds = [],
        #[\SensitiveParameter] ?string $organisationId = null,
    ): array {
        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Export public IDs must be UUIDs.');
            }
        }

        if ($organisationId !== null) {
            throw new OrganisationScopeUnsupportedException('The API key schema cannot filter exports by organisation.');
        }

        try {
            $credentials = $this->repository->exportForUser($userId, $userPublicId, $publicIds);
        } catch (QueryException) {
            // Laravel query errors can include bound personal values.
            throw new RuntimeException('API key export could not read its database rows.');
        }

        $keyIdsByPublicId = [];
        $rows = [];
        $attributedCredentials = $credentials['attributed'];

        foreach ($credentials['owned'] as $credential) {
            $keyId = $credential['id'] ?? null;
            $publicId = $credential['public_id'] ?? null;

            if (! is_string($publicId) || (! is_int($keyId) && ! is_string($keyId))) {
                throw new RuntimeException('API key export rows need their id and public_id columns.');
            }

            // A key reassigned after the snapshot belongs to its current owner: the subject sees a reference at most.
            if (! $this->isOwnedBySubject($credential, [$userPublicId, ...$publicIds])) {
                $attributedCredentials[] = $credential;

                continue;
            }

            // The internal ID only addresses the cache buckets; it is not exported.
            $keyIdsByPublicId[$publicId] = $keyId;
            // Two rows per key: what the person set (portable) and what the package observed.
            $relations = $this->relations($credential, $userId, isOwner: true) + ['public_id' => $publicId];
            $rows[] = ['basis' => self::PROVIDED] + $relations + $this->columns($credential, $this->providedColumns());
            $rows[] = ['basis' => self::OBSERVED] + $relations + $this->columns($credential, $this->observedColumns());
        }

        foreach ($attributedCredentials as $credential) {
            if ($this->isSubject($credential['created_by'] ?? null, $userId) || $this->isSubject($credential['revoked_by'] ?? null, $userId)) {
                $rows[] = ['basis' => self::OBSERVED] + $this->relations($credential, $userId, isOwner: false) + $this->columns($credential, $this->attributedColumns());
            }
        }

        return [
            // The store basis is the floor for a mixed store; each row's basis overrides it (F37).
            'api_keys' => ['basis' => self::OBSERVED, 'rows' => $rows],
            // Only the keys the subject owns now: a snapshot UUID may name a key that changed owner.
            ...$this->cacheStores($keyIdsByPublicId),
        ];
    }

    /**
     * Whether the subject owns, created or revoked the credential, without
     * the internal user IDs of anyone involved.
     *
     * @param  array<string, mixed>  $credential
     * @return array{is_owner: bool, is_creator: bool, is_revoker: bool}
     */
    private function relations(#[\SensitiveParameter] array $credential, #[\SensitiveParameter] string $userId, bool $isOwner): array
    {
        return [
            'is_owner' => $isOwner,
            'is_creator' => $this->isSubject($credential['created_by'] ?? null, $userId),
            'is_revoker' => $this->isSubject($credential['revoked_by'] ?? null, $userId),
        ];
    }

    /**
     * Ownership is the row's current owner principal, never the snapshot's
     * key UUIDs. A product without principals leaves the column out or null,
     * and its repository's match stands.
     *
     * @param  array<string, mixed>  $credential
     * @param  list<string>  $subjectPublicIds
     */
    private function isOwnedBySubject(#[\SensitiveParameter] array $credential, #[\SensitiveParameter] array $subjectPublicIds): bool
    {
        $ownerPrincipalId = $credential['owner_principal_id'] ?? null;

        return ! is_string($ownerPrincipalId) || in_array(strtolower($ownerPrincipalId), array_map(strtolower(...), $subjectPublicIds), true);
    }

    private function isSubject(mixed $storedUserId, string $userId): bool
    {
        return is_scalar($storedUserId) && (string) $storedUserId === $userId;
    }

    /**
     * @param  array<string, mixed>  $credential
     * @param  list<string>  $columns
     * @return array<string, scalar|null>
     */
    private function columns(#[\SensitiveParameter] array $credential, array $columns): array
    {
        $exported = [];

        foreach ($columns as $column) {
            if (array_key_exists($column, $credential)) {
                $exported[$column] = in_array($column, $this->timestampColumns(), true)
                    ? $this->timestamp($credential[$column])
                    : $this->scalar($credential[$column]);
            }
        }

        return $exported;
    }

    /**
     * Stored timestamps are UTC (reference schema), so a naive `Y-m-d H:i:s`
     * string is read as UTC; the cache timers hold Unix seconds.
     */
    private function timestamp(#[\SensitiveParameter] mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            $instant = match (true) {
                $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value),
                // Redis and Memcached hand numbers back as digit strings.
                is_int($value), is_string($value) && ctype_digit($value) => new \DateTimeImmutable('@'.$value),
                is_string($value) => new \DateTimeImmutable($value, new \DateTimeZone('UTC')),
                default => throw new RuntimeException,
            };
        } catch (Throwable) {
            // The parser's message would quote the stored value.
            throw new RuntimeException('API key export found a malformed timestamp.');
        }

        return $instant->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::RFC3339);
    }

    /** JSON columns arrive as stored strings; a product that decodes them gets them re-encoded. */
    private function scalar(#[\SensitiveParameter] mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \BackedEnum => $value->value,
            default => json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    /**
     * @param  array<string, int|string>  $keyIdsByPublicId
     * @return array<string, array{basis: 'observed', rows: list<array<string, scalar|null>>}>
     */
    private function cacheStores(#[\SensitiveParameter] array $keyIdsByPublicId): array
    {
        $stores = [];

        try {
            foreach (SubjectCacheEntries::byStore($keyIdsByPublicId, []) as $store => $entries) {
                // Reading the store itself dispatches no cache hit/miss events with the subject's keys.
                $values = $this->readWithoutWriting(Cache::store($store)->getStore(), array_keys($entries));
                $rows = [];

                foreach ($entries as $cacheKey => $entry) {
                    $value = $values[$cacheKey] ?? null;

                    if ($value !== null) {
                        $rows[] = [
                            'public_id' => $entry['publicId'],
                            'entry' => $entry['entry'],
                            'value' => str_ends_with($entry['entry'], '_resets_at') ? $this->timestamp($value) : $this->scalar($value),
                        ];
                    }
                }

                $stores['cache:'.$store] = ['basis' => self::OBSERVED, 'rows' => $rows];
            }
        } catch (Throwable) {
            throw new RuntimeException('API key export could not read its cache entries.');
        }

        return $stores;
    }

    /**
     * Laravel's database and file stores delete an expired entry when they read
     * it. The export must not write: the database read runs in a transaction
     * that is rolled back, and expired files are skipped before the read.
     * Redis and Memcached expire entries themselves; the array store lives in
     * the process only.
     *
     * @param  list<string>  $cacheKeys
     * @return array<mixed> Cache key => value, null when absent.
     */
    private function readWithoutWriting(Store $store, array $cacheKeys): array
    {
        if ($store instanceof DatabaseStore) {
            $connection = $store->getConnection();
            $connection->beginTransaction();

            try {
                return $store->many($cacheKeys);
            } finally {
                $connection->rollBack();
            }
        }

        if ($store instanceof FileStore) {
            // The store's own clock, so a travelled test clock and the store agree.
            $cacheKeys = array_filter($cacheKeys, static function (string $cacheKey) use ($store): bool {
                $path = $store->path($cacheKey);

                return is_file($path) && Carbon::now()->getTimestamp() < (int) file_get_contents($path, length: 10);
            });
        }

        return $store->many($cacheKeys);
    }

    /**
     * What the person set on a key they own: portable (Art. 20).
     *
     * @return list<string>
     */
    private function providedColumns(): array
    {
        return [
            'name', 'description', 'scopes', 'ip_allowlist', 'restrictions', 'rate_limit_per_minute',
            'rate_limit_per_day', 'rate_limit_per_month', 'metadata', 'expires_at',
        ];
    }

    /**
     * What the package recorded about a key the person owns: access only
     * (Art. 15). Secrets and the internal ID are left out.
     *
     * @return list<string>
     */
    private function observedColumns(): array
    {
        return [
            'key_prefix', 'token_version', 'hash_algorithm', 'previous_key_prefix', 'previous_key_valid_until',
            'credential_kind', 'oauth_client_id', 'owner_principal_id', 'expiry_notified_at', 'last_used_at',
            'last_used_ip', 'last_used_user_agent', 'last_rotated_at', 'exposed_at', 'exposure_source',
            'revoked_at', 'revocation_reason', 'revocation_note', 'created_at', 'updated_at',
        ];
    }

    /**
     * Another owner's credential is a reference only: its type and public ID,
     * whether the subject created or revoked it, and when. Never its values.
     *
     * @return list<string>
     */
    private function attributedColumns(): array
    {
        return ['public_id', 'credential_kind', 'created_at', 'revoked_at'];
    }

    /** @return list<string> */
    private function timestampColumns(): array
    {
        return [
            'previous_key_valid_until', 'expires_at', 'expiry_notified_at', 'last_used_at', 'last_rotated_at',
            'exposed_at', 'revoked_at', 'created_at', 'updated_at',
        ];
    }
}
