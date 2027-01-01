<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use Qiick\ApiKeys\Tests\Support\ErasureTestCase;
use Qiick\Standards\Erasure\Support\ErasureFixture;
use Qiick\Standards\Erasure\Support\ErasurePerson;

/**
 * Seeds the configured attempt store's api-keys:v1:key:{uuid} minute, :day, :month and :first-use
 * counters with their :timer entries through the package limiter. The same
 * store holds the sent marker api-keys:v1:legacy-format-warning:{uuid}:{cutoff}
 * through the package warning gate, and the default array store holds the marker of a
 * product that configured its dedicated store later. The IP-only 60-second failure brake has no
 * association to a user or credential.
 */
return new class implements ErasureFixture
{
    /** Keep fixture user IDs distinct and long enough for the E7 leak scan. */
    private int $nextUserId = 100_000_000;

    /** Keep key IDs distinct across all seeds and long enough for the export leak check. */
    private int $nextKeyId = 101_000_000;

    public function packageName(): string
    {
        return 'qiick/laravel-api-keys';
    }

    public function eraserClass(): string
    {
        return ApiKeysEraser::class;
    }

    public function connectionName(): ?string
    {
        return 'api_keys_erasure';
    }

    public function tables(): array
    {
        return ['api_keys' => array_fill_keys([
            'public_id', 'name', 'description', 'key_prefix', 'key_hash',
            'previous_key_prefix', 'previous_key_hash', 'oauth_client_id', 'owner_principal_id',
            'created_by', 'scopes', 'ip_allowlist', 'restrictions', 'metadata',
            'expiry_notice_claim_token', 'last_used_ip', 'last_used_user_agent', 'revoked_by', 'revocation_note',
        ], 'personal') + array_fill_keys([
            'id', 'token_version', 'hash_algorithm', 'previous_key_valid_until',
            'credential_kind', 'organisation_id', 'ceiling_principal_id', 'rate_limit_per_minute', 'rate_limit_per_day', 'rate_limit_per_month',
            'expires_at', 'expiry_notified_at', 'expiry_notice_claimed_at', 'last_used_at',
            'last_rotated_at', 'exposed_at', 'exposure_source', 'revoked_at', 'revocation_reason',
            'created_at', 'updated_at',
        ], 'other'), 'principals' => ['id' => 'other']];
    }

    public function retainedCleartextColumns(): array
    {
        return [];
    }

    public function diskPaths(ErasurePerson $person): array
    {
        return [];
    }

    public function additionalConnections(): array
    {
        return [];
    }

    public function makePerson(): ErasurePerson
    {
        $userId = $this->nextUserId++;
        DB::table('users')->insert(['id' => $userId]);

        return ErasurePerson::fresh((string) $userId);
    }

    public function seed(ErasurePerson $person, ?string $organisationId): void
    {
        // E10 seeds the same subject twice. The second boundary needs a new key,
        // while the first key retains the snapshot UUID and cache identities.
        $isAdditionalKey = DB::table('api_keys')->where('public_id', $person->publicIds[1])->exists();
        DB::table('api_keys')->insert([
            'id' => $this->nextKeyId++,
            'public_id' => $isAdditionalKey ? (string) Str::uuid() : $person->publicIds[1],
            'name' => $person->identifiers[2],
            'description' => $person->identifiers[0],
            'key_prefix' => Str::random(32),
            'key_hash' => hash('sha256', Str::random(32)),
            'token_version' => 1,
            'hash_algorithm' => 'sha256',
            'previous_key_prefix' => Str::random(32),
            'previous_key_hash' => hash('sha256', Str::random(32)),
            'previous_key_valid_until' => now()->addDay(),
            'credential_kind' => 'oauth_grant',
            'oauth_client_id' => (string) Str::uuid(),
            'organisation_id' => $organisationId,
            'owner_principal_id' => $person->publicIds[0],
            // This stand-in principal carries no subject data. Access owns
            // erasure of real ceiling principal rows after the key is unlinked.
            'ceiling_principal_id' => ErasureTestCase::FIXTURE_CEILING,
            'created_by' => $person->userId,
            'scopes' => json_encode([$person->identifiers[1]], JSON_THROW_ON_ERROR),
            'ip_allowlist' => json_encode([$person->otherPersonalValues[0].'/32'], JSON_THROW_ON_ERROR),
            'restrictions' => json_encode(['v' => 1, 'request' => ['route_names' => [$person->identifiers[1]]]], JSON_THROW_ON_ERROR),
            'metadata' => json_encode(['labels' => [$person->identifiers[1]]], JSON_THROW_ON_ERROR),
            'expiry_notice_claim_token' => Str::random(64),
            'last_used_ip' => $person->otherPersonalValues[0],
            'last_used_user_agent' => $person->otherPersonalValues[1],
            'revoked_by' => $person->userId,
            'revocation_note' => $person->identifiers[0],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($isAdditionalKey) {
            return;
        }

        $limiter = app(AttemptLimiterContract::class);

        foreach ($this->attemptKeys($person) as $key) {
            $limiter->hit($key, 3600);
        }

        $gate = app(LegacyFormatWarningGateContract::class);
        $marker = $this->warningKey($person);
        $lease = $gate->claim($marker, 900);
        $gate->markSent($marker, $lease ?? throw new LogicException('Expected a fresh warning lease.'));
        // Written before the product configured a dedicated store.
        Cache::forever($marker, 'sent');
    }

    public function supportsOrganisationScope(): bool
    {
        return true;
    }

    public function organisationScopedTables(): array
    {
        return ['api_keys'];
    }

    public function cacheKeys(ErasurePerson $person): array
    {
        $keys = ['array' => [$this->warningKey($person)], config('api-keys.cache_store') => [$this->warningKey($person)]];

        foreach ($this->attemptKeys($person) as $key) {
            $keys[config('api-keys.cache_store')][] = $key;
            $keys[config('api-keys.cache_store')][] = $key.':timer';
        }

        return $keys;
    }

    public function call(Closure $erase): object
    {
        return $erase();
    }

    /** @return list<string> */
    private function attemptKeys(ErasurePerson $person): array
    {
        $base = 'api-keys:v1:key:'.$person->publicIds[1];

        return [$base, $base.':day', $base.':month', $base.':first-use'];
    }

    private function warningKey(ErasurePerson $person): string
    {
        return 'api-keys:v1:legacy-format-warning:'.$person->publicIds[1].':'.ErasureTestCase::LEGACY_CUTOFF;
    }
};
