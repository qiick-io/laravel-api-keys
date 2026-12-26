<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyLinkedTextErasureRepositoryContract;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use stdClass;

/**
 * A product adapter over the reference schema. The fixture supplies the
 * person's principal IDs in the snapshot, as a product orchestrator would.
 */
final class ReferenceErasureRepository implements ApiKeyLinkedTextErasureRepositoryContract
{
    public const string TOMBSTONE_PRINCIPAL = '00000000-0000-4000-8000-000000000000';

    /**
     * @param  array<string, array<string, int|string>>  $keyIdsBySubjectPublicId  Encrypted global request fixture.
     * @param  array<string, array<string, array<string, int|string>>>  $keyIdsByOrganisation  Encrypted scoped request fixture.
     */
    public function __construct(
        private readonly array $keyIdsBySubjectPublicId = [],
        private readonly array $keyIdsByOrganisation = [],
    ) {}

    public function connection(): Connection
    {
        return DB::connection('api_keys_erasure');
    }

    public function keyIdsFromSnapshot(
        #[\SensitiveParameter] string $userPublicId,
        #[\SensitiveParameter] ?string $organisationId = null,
    ): array {
        $snapshots = $organisationId === null ? $this->keyIdsBySubjectPublicId : ($this->keyIdsByOrganisation[$organisationId] ?? []);

        return $snapshots[$userPublicId] ?? [];
    }

    public function eraseForUser(
        string $userId,
        string $userPublicId,
        string $mode,
        array $publicIds,
        array $identifiers,
        bool $isDryRun,
        ?string $organisationId = null,
    ): array {
        $connection = $this->connection();
        $scopedKeys = $connection->table('api_keys')
            ->when($organisationId !== null, fn ($query) => $query->where('organisation_id', $organisationId));
        $owned = (clone $scopedKeys)->where(fn (Builder $query) => $query
            ->whereIn('owner_principal_id', [$userPublicId, ...$publicIds])
            ->orWhereIn('public_id', $publicIds));
        $keyIdsByPublicId = $owned->lockForUpdate()->pluck('id', 'public_id')->all();
        $otherKeys = (clone $scopedKeys)
            ->whereNotIn('id', $keyIdsByPublicId)
            ->where(fn (Builder $query) => $query->where('created_by', $userId)->orWhere('revoked_by', $userId))
            ->lockForUpdate()
            ->get(['id', 'created_by', 'revoked_by', 'name', 'description', 'revocation_note', 'metadata']);
        $isDeleting = $mode === ApiKeysEraser::DELETE;
        $anonymised = 0;
        $pattern = $this->identifierPattern($userPublicId, $publicIds, $identifiers);

        foreach ($otherKeys as $key) {
            $attribution = (string) $key->created_by === $userId ? ['created_by' => null] : [];

            if ((string) $key->revoked_by === $userId) {
                $attribution += ['revoked_by' => null, 'revocation_note' => null];
            }

            if ($attribution !== []) {
                $anonymised++;

                if (! $isDryRun) {
                    $attribution += $this->redactedText($key, $pattern);
                    $connection->table('api_keys')->where('id', $key->id)->update($attribution);
                }
            }
        }

        if (! $isDryRun) {
            foreach ($keyIdsByPublicId as $keyId) {
                $key = $connection->table('api_keys')->where('id', $keyId);
                $isDeleting ? $key->delete() : $key->update($this->tombstoneValues());
            }
        }

        return [
            'deleted' => $isDeleting ? count($keyIdsByPublicId) : 0,
            'anonymised' => $anonymised + ($isDeleting ? 0 : count($keyIdsByPublicId)),
            'keyIdsByPublicId' => $keyIdsByPublicId,
        ];
    }

    /**
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     */
    private function identifierPattern(string $userPublicId, array $publicIds, array $identifiers): string
    {
        $emails = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false);
        $ips = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_IP) !== false);
        $patterns = [$this->wholeTokenPattern([$userPublicId, ...$publicIds], '\p{L}\p{M}\p{N}_\-')];

        if ($emails !== []) {
            $patterns[] = $this->wholeTokenPattern($emails, '\p{L}\p{M}\p{N}_@!#$%&\x27*+\/=?^\x60{|}\x7e\-', hasDottedParts: true);
        }

        if ($ips !== []) {
            // A colon may join IPv6 segments, including an IPv4-mapped suffix.
            $patterns[] = $this->wholeTokenPattern($ips, '\p{L}\p{N}_%:/\-', hasDottedParts: true);
        }

        return '~'.implode('|', $patterns).'~iur';
    }

    /** @param array<int, string> $identifiers */
    private function wholeTokenPattern(array $identifiers, string $tokenCharacters, bool $hasDottedParts = false): string
    {
        $alternatives = array_map(static fn (string $identifier): string => preg_quote($identifier, '~'), $identifiers);

        // A dot can continue a domain or IP address, or end a sentence.
        $leadingDot = $hasDottedParts ? '(?<![\p{L}\p{M}\p{N}]\.)' : '';
        $trailingDot = $hasDottedParts ? '|\.[\p{L}\p{M}\p{N}]' : '';

        return '(?<!['.$tokenCharacters.'])'.$leadingDot.'(?:'.implode('|', $alternatives).')(?!['.$tokenCharacters.']'.$trailingDot.')';
    }

    /** @return array<string, string> */
    private function redactedText(stdClass $key, string $pattern): array
    {
        $changes = [];

        foreach (['name', 'description', 'revocation_note'] as $column) {
            if (isset($key->{$column})) {
                $changes[$column] = $this->redact($pattern, $key->{$column});
            }
        }

        if ($key->metadata !== null) {
            $metadata = json_decode($key->metadata, flags: JSON_THROW_ON_ERROR);
            $redacted = $this->redactMetadata($pattern, $metadata);

            if ($redacted != $metadata) {
                $changes['metadata'] = json_encode($redacted, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        return $changes;
    }

    private function redact(string $pattern, string $text): string
    {
        return preg_replace($pattern, '*', $text) ?? throw new \RuntimeException('Erasure could not redact credential text.');
    }

    private function redactMetadata(string $pattern, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactMetadata($pattern, $item), $value);
        }

        if ($value instanceof stdClass) {
            $redacted = new stdClass;

            foreach (get_object_vars($value) as $property => $item) {
                if ($this->redact($pattern, (string) $property) === (string) $property) {
                    $redacted->{$property} = $this->redactMetadata($pattern, $item);
                }
            }

            return $redacted;
        }

        return is_string($value) ? $this->redact($pattern, $value) : $value;
    }

    /** @return array<string, mixed> */
    private function tombstoneValues(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => 'Erased credential',
            'description' => null,
            'key_prefix' => Str::random(32),
            'key_hash' => hash('sha256', Str::random(64)),
            'previous_key_prefix' => null,
            'previous_key_hash' => null,
            'previous_key_valid_until' => null,
            'credential_kind' => 'api_key',
            'oauth_client_id' => null,
            'owner_principal_id' => self::TOMBSTONE_PRINCIPAL,
            'ceiling_principal_id' => null,
            'created_by' => null,
            'scopes' => '[]',
            'ip_allowlist' => null,
            'restrictions' => null,
            'metadata' => null,
            'expiry_notice_claimed_at' => null,
            'expiry_notice_claim_token' => null,
            'last_used_at' => null,
            'last_used_ip' => null,
            'last_used_user_agent' => null,
            'revoked_at' => now(),
            'revoked_by' => null,
            'revocation_reason' => 'owner',
            'revocation_note' => null,
        ];
    }
}
