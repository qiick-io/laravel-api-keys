<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\ExpiryNoticeClaimSqlService;

/**
 * @api In-memory repository for authenticator tests.
 *
 * Expiry-notice claim uses a per-key monotonic CAS version so a stale
 * observed version cannot win after another writer advanced the row
 * (mirrors `UPDATE … WHERE …` affected-row semantics).
 *
 * @phpstan-type RepositoryState \stdClass&object{
 *     records: list<ApiKeyRecordContract>,
 *     recordedUsages: list<array{record: ApiKeyRecordContract, ip: ?string, userAgent: ?string, usedAt: \DateTimeImmutable}>,
 *     expiryNotifications: list<array{record: ApiKeyRecordContract, notifiedAt: \DateTimeImmutable}>,
 *     claimTokens: array<string, string>,
 *     claimTokensUsed: list<string>,
 * }
 */
final class FakeApiKeyRepository implements ApiKeyRepositoryContract
{
    use EnsuresTestingEnvironmentTrait;

    private const array HISTORY_PROPERTIES = ['recordedUsages', 'expiryNotifications', 'claimTokensUsed'];

    private \SensitiveParameterValue $wrappedState;

    /** @var list<array{record: ApiKeyRecordContract, ip: ?string, userAgent: ?string, usedAt: \DateTimeImmutable}> */
    public array $recordedUsages;

    /** @var list<array{record: ApiKeyRecordContract, notifiedAt: \DateTimeImmutable}> */
    public array $expiryNotifications;

    /**
     * Monotonic CAS token per public id (claim / mark / release).
     *
     * @var array<string, int>
     */
    private array $casVersions = [];

    /**
     * Every token passed to a claim, in call order.
     *
     * @var list<string>
     */
    public array $claimTokensUsed;

    private ?\DateTimeImmutable $now;

    /**
     * @param  list<ApiKeyRecordContract>  $records
     */
    public function __construct(#[\SensitiveParameter] array $records = [], ?\DateTimeImmutable $now = null)
    {
        self::ensureTestingEnvironment();

        // History remains mutable by callers, but exporters must not walk its records or claim tokens.
        unset($this->recordedUsages, $this->expiryNotifications, $this->claimTokensUsed);
        $this->wrappedState = new \SensitiveParameterValue((object) [
            'records' => $records,
            'recordedUsages' => [],
            'expiryNotifications' => [],
            'claimTokens' => [],
            'claimTokensUsed' => [],
        ]);
        $this->now = $now;
    }

    /**
     * @internal
     *
     * @return array<array-key, mixed>
     */
    public function &__get(#[\SensitiveParameter] string $name): array
    {
        $this->assertIsHistoryProperty($name);
        $state = $this->state();

        return $state->{$name};
    }

    /** @internal */
    public function __set(#[\SensitiveParameter] string $name, #[\SensitiveParameter] mixed $value): void
    {
        $this->assertIsHistoryProperty($name);

        if (! is_array($value)) {
            throw new \TypeError('Fake API key repository history must be an array.');
        }

        $this->state()->{$name} = $value;
    }

    /** @internal */
    public function __isset(string $name): bool
    {
        return in_array($name, self::HISTORY_PROPERTIES, true) && isset($this->state()->{$name});
    }

    /** @internal */
    public function __unset(#[\SensitiveParameter] string $name): void
    {
        $this->assertIsHistoryProperty($name);
        unset($this->state()->{$name});
    }

    public function __clone(): void
    {
        $this->wrappedState = new \SensitiveParameterValue(clone $this->state());
    }

    /** @return array{casVersions: array<string, int>, now: \DateTimeImmutable|null} */
    public function __serialize(): array
    {
        return ['casVersions' => $this->casVersions, 'now' => $this->now];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        throw new \LogicException('FakeApiKeyRepository must not be unserialized; records and claims are omitted.');
    }

    /** @phpstan-assert 'recordedUsages'|'expiryNotifications'|'claimTokensUsed' $name */
    private function assertIsHistoryProperty(#[\SensitiveParameter] string $name): void
    {
        if (! in_array($name, self::HISTORY_PROPERTIES, true)) {
            throw new \Error('Unknown fake API key repository history property.');
        }
    }

    /**
     * Keep record references and the live expiry-notice claim for each public ID opaque.
     *
     * @return RepositoryState
     */
    private function state(): \stdClass
    {
        /** @var RepositoryState $state */
        $state = $this->wrappedState->getValue();

        return $state;
    }

    /**
     * @return list<ApiKeyRecordContract>
     */
    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable
    {
        $matches = [];
        $now = $this->now ?? new \DateTimeImmutable('now');

        foreach ($this->state()->records as $record) {
            if ($record->keyPrefix() === $keyPrefix) {
                $matches[] = $record;

                continue;
            }

            if (
                $record->previousKeyPrefix() === $keyPrefix
                && $record->previousKeyValidUntil() !== null
                && $now < $record->previousKeyValidUntil()
            ) {
                $matches[] = $record;
            }
        }

        return $matches;
    }

    public function findByPublicId(string $publicId): ?ApiKeyRecordContract
    {
        foreach ($this->state()->records as $record) {
            if ($record->publicId() === $publicId) {
                return $record;
            }
        }

        return null;
    }

    public function recordUsage(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        ?string $ip,
        ?string $userAgent,
        \DateTimeImmutable $usedAt,
    ): void {
        $this->recordedUsages[] = [
            'record' => $record,
            'ip' => $ip,
            'userAgent' => $userAgent,
            'usedAt' => $usedAt,
        ];
    }

    public function expiringUnnotified(\DateTimeImmutable $from, \DateTimeImmutable $until): iterable
    {
        $matches = [];

        foreach ($this->state()->records as $record) {
            if ($record->credentialKind() !== CredentialKindEnum::ApiKey) {
                continue;
            }

            if ($record->revokedAt() !== null) {
                continue;
            }

            if ($record->expiryNotifiedAt() !== null) {
                continue;
            }

            $expiresAt = $record->expiresAt();

            if ($expiresAt === null || $expiresAt <= $from || $expiresAt > $until) {
                continue;
            }

            $matches[] = $record;
        }

        return $matches;
    }

    public function markExpiryNotified(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        \DateTimeImmutable $notifiedAt,
        #[\SensitiveParameter] string $claimToken,
    ): bool {
        $publicId = $record->publicId();
        $current = $this->findByPublicId($publicId) ?? $record;

        if (! $this->holdsClaim($current, $record, $claimToken)) {
            return false;
        }

        $this->casVersions[$publicId] = ($this->casVersions[$publicId] ?? 0) + 1;
        unset($this->state()->claimTokens[$publicId]);
        $this->expiryNotifications[] = [
            'record' => $current,
            'notifiedAt' => $notifiedAt,
        ];

        if ($current instanceof InMemoryApiKeyRecord) {
            $updated = $current
                ->withExpiryNotifiedAt($notifiedAt)
                ->withExpiryNoticeClaimedAt(null);
            $this->replaceRecord($publicId, $updated);
        }

        return true;
    }

    public function claimExpiryNotice(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        #[\SensitiveParameter] string $claimToken,
    ): bool {
        return $this->claimExpiryNoticeWithObservedVersion(
            $record,
            $now,
            $leaseSeconds,
            $this->casVersions[$record->publicId()] ?? 0,
            $claimToken,
        );
    }

    /**
     * Observe the current CAS version for a key (tests that simulate a stale writer).
     */
    public function casVersionFor(string $publicId): int
    {
        return $this->casVersions[$publicId] ?? 0;
    }

    /**
     * Attempt a claim that already observed `$observedVersion` (stale CAS probe).
     */
    public function claimExpiryNoticeWithObservedVersion(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        int $observedVersion,
        #[\SensitiveParameter] string $claimToken,
    ): bool {
        $publicId = $record->publicId();
        $current = $this->findByPublicId($publicId) ?? $record;
        $this->claimTokensUsed[] = $claimToken;

        if ($current->revokedAt() !== null || $current->expiryNotifiedAt() !== null || ! $this->isSameExpiry($current, $record)) {
            return false;
        }

        $claimedAt = $current->expiryNoticeClaimedAt();

        if ($claimedAt !== null && $claimedAt >= $now->modify('-'.$leaseSeconds.' seconds')) {
            return false;
        }

        if (($this->casVersions[$publicId] ?? 0) !== $observedVersion) {
            return false;
        }

        $this->casVersions[$publicId] = $observedVersion + 1;

        // Only a record the fake can stamp holds a claim, as only a stored row can in SQL.
        if ($current instanceof InMemoryApiKeyRecord) {
            $this->state()->claimTokens[$publicId] = $claimToken;
            $this->replaceRecord($publicId, $current->withExpiryNoticeClaimedAt($now));
        }

        return true;
    }

    public function releaseExpiryNotice(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        #[\SensitiveParameter] string $claimToken,
    ): void {
        $publicId = $record->publicId();
        $current = $this->findByPublicId($publicId) ?? $record;

        if (! $this->holdsClaim($current, $record, $claimToken)) {
            return;
        }

        $this->casVersions[$publicId] = ($this->casVersions[$publicId] ?? 0) + 1;
        unset($this->state()->claimTokens[$publicId]);

        if ($current instanceof InMemoryApiKeyRecord) {
            $this->replaceRecord($publicId, $current->withExpiryNoticeClaimedAt(null));
        }
    }

    /**
     * Like {@see ExpiryNoticeClaimSqlService::markNotified()} and `release()`: the row is
     * unsent, still holds this claim's token, and still has the selected expiry.
     */
    private function holdsClaim(
        #[\SensitiveParameter] ApiKeyRecordContract $current,
        #[\SensitiveParameter] ApiKeyRecordContract $selected,
        #[\SensitiveParameter] string $claimToken,
    ): bool {
        return $current->expiryNotifiedAt() === null
            && ($this->state()->claimTokens[$current->publicId()] ?? null) === $claimToken
            && $this->isSameExpiry($current, $selected);
    }

    /**
     * Within {@see ExpiryNoticeClaimSqlService::expiryWindow()}, as the SQL matches it.
     */
    private function isSameExpiry(
        #[\SensitiveParameter] ApiKeyRecordContract $current,
        #[\SensitiveParameter] ApiKeyRecordContract $selected,
    ): bool {
        $currentExpiry = $current->expiresAt();
        $selectedExpiry = $selected->expiresAt();

        if ($currentExpiry === null || $selectedExpiry === null) {
            return $currentExpiry === $selectedExpiry;
        }

        [$from, $until] = ExpiryNoticeClaimSqlService::expiryWindow($selectedExpiry);

        return $currentExpiry >= $from && $currentExpiry <= $until;
    }

    public function findActiveLegacy(): iterable
    {
        $matches = [];

        foreach ($this->state()->records as $record) {
            if ($record->credentialKind() !== CredentialKindEnum::ApiKey) {
                continue;
            }

            if ($record->revokedAt() !== null) {
                continue;
            }

            if ($record->tokenVersion() !== 0) {
                continue;
            }

            $matches[] = $record;
        }

        return $matches;
    }

    /**
     * @param  list<ApiKeyRecordContract>  $records
     */
    public function setRecords(#[\SensitiveParameter] array $records): void
    {
        $this->state()->records = $records;
    }

    public function withNow(\DateTimeImmutable $now): self
    {
        $clone = clone $this;
        $clone->now = $now;

        return $clone;
    }

    private function replaceRecord(string $publicId, #[\SensitiveParameter] InMemoryApiKeyRecord $updated): void
    {
        foreach ($this->state()->records as $index => $existing) {
            if ($existing->publicId() === $publicId) {
                $this->state()->records[$index] = $updated;
            }
        }
    }
}
