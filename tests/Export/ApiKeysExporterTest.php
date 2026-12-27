<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use Qiick\ApiKeys\Erasure\OrganisationScopeUnsupportedException;
use Qiick\ApiKeys\Export\ApiKeysExporter;
use Qiick\ApiKeys\Tests\Support\ErasureTestCase;
use Qiick\Standards\Erasure\Support\ErasurePerson;

require_once __DIR__.'/../Erasure/Support/ErasureFixture.php';
require_once __DIR__.'/../Erasure/Support/ErasurePerson.php';

/**
 * Export conformance (fleet F37, X1–X9): the exporter mirrors the eraser. It
 * reuses the erasure fixture, so every store the eraser clears is seeded here.
 */

/** @return array{0: object, 1: ErasurePerson} */
function seededExportSubject(): array
{
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);

    return [$fixture, $subject];
}

/** @return array<string, mixed> */
function exportFor(ErasurePerson $person): array
{
    return app(ApiKeysExporter::class)->export($person->userId, $person->userPublicId, $person->publicIds);
}

it('X1: resolves from the container without arguments', function (): void {
    expect(app(ApiKeysExporter::class))->toBeInstanceOf(ApiKeysExporter::class);
});

it('X2: returns exactly the stores the eraser reports, each with a basis and a list of rows', function (?string $attemptStore): void {
    config()->set('api-keys.cache_store', $attemptStore);
    [, $subject] = seededExportSubject();

    $export = exportFor($subject);
    $report = app(ApiKeysEraser::class)->erase(...$subject->arguments('delete', isDryRun: true));

    expect(array_keys($export))->toBe(array_keys($report->stores))
        // A mixed store takes the conservative floor; its rows carry their own basis.
        ->and(array_column($export['api_keys']['rows'], 'basis'))->toBe([ApiKeysExporter::PROVIDED, ApiKeysExporter::OBSERVED]);

    foreach ($export as $section) {
        expect(array_keys($section))->toBe(['basis', 'rows'])
            ->and($section['basis'])->toBe(ApiKeysExporter::OBSERVED)
            ->and($section['rows'])->toBeList();
    }
})->with([
    'separate attempt store' => 'api-key-attempts',
    'default store for both' => null,
]);

it('X3: writes nothing, dispatches nothing and leaves the cache as it was', function (): void {
    [$fixture, $subject] = seededExportSubject();
    $rowsBefore = DB::table('api_keys')->orderBy('id')->get();
    $cacheBefore = [];

    foreach ($fixture->cacheKeys($subject) as $store => $keys) {
        foreach ($keys as $key) {
            $cacheBefore[$store.'|'.$key] = Cache::store($store)->get($key);
        }
    }

    $connection = DB::connection();
    $connection->enableQueryLog();
    Event::fake();

    exportFor($subject);

    Event::assertNothingDispatched();
    expect(array_filter($connection->getQueryLog(), static fn (array $query): bool => ! str_starts_with(strtolower($query['query']), 'select')))->toBe([])
        ->and(DB::table('api_keys')->orderBy('id')->get())->toEqual($rowsBefore);

    foreach ($fixture->cacheKeys($subject) as $store => $keys) {
        foreach ($keys as $key) {
            expect(Cache::store($store)->get($key))->toBe($cacheBefore[$store.'|'.$key]);
        }
    }
});

it('X4: leaves out token hashes, the claim token and internal IDs', function (): void {
    [, $subject] = seededExportSubject();
    $stored = DB::table('api_keys')->where('public_id', $subject->publicIds[1])->sole();

    $encoded = json_encode(exportFor($subject), JSON_THROW_ON_ERROR);

    foreach ([$stored->key_hash, $stored->previous_key_hash, $stored->expiry_notice_claim_token] as $secret) {
        expect($encoded)->not->toContain($secret);
    }

    expect($encoded)->not->toContain('"id"')
        ->not->toContain('"created_by"')
        ->not->toContain('"revoked_by"')
        ->not->toContain('"key_hash"')
        ->not->toContain('"previous_key_hash"')
        ->not->toContain('"expiry_notice_claim')
        ->not->toContain((string) $stored->id);
});

it('X5: returns the subject\'s credential with every exported column, as JSON scalars and RFC 3339 UTC timestamps', function (): void {
    [, $subject] = seededExportSubject();
    DB::table('api_keys')->where('public_id', $subject->publicIds[1])->update([
        'last_used_at' => '2026-11-30 08:15:00',
        'expiry_notified_at' => '2026-11-20 09:00:00',
        'exposed_at' => '2026-11-21 10:00:00',
        'revocation_reason' => 'client',
    ]);

    [$provided, $observed] = exportFor($subject)['api_keys']['rows'];
    $relations = ['is_owner' => true, 'is_creator' => true, 'is_revoker' => true, 'public_id' => $subject->publicIds[1]];

    expect($provided)->toMatchArray(['basis' => 'provided'] + $relations + [
        'name' => $subject->identifiers[2],
        'description' => $subject->identifiers[0],
        'scopes' => json_encode([$subject->identifiers[1]], JSON_THROW_ON_ERROR),
    ])->and(array_keys($provided))->toBe([
        'basis', 'is_owner', 'is_creator', 'is_revoker', 'public_id',
        'name', 'description', 'scopes', 'ip_allowlist', 'restrictions', 'rate_limit_per_minute',
        'rate_limit_per_day', 'rate_limit_per_month', 'metadata', 'expires_at',
    ])->and($observed)->toMatchArray(['basis' => 'observed'] + $relations + [
        'owner_principal_id' => $subject->publicIds[0],
        'credential_kind' => 'oauth_grant',
        'last_used_ip' => $subject->otherPersonalValues[0],
        'last_used_user_agent' => $subject->otherPersonalValues[1],
        'revocation_note' => $subject->identifiers[0],
        'revocation_reason' => 'client',
        'last_used_at' => '2026-11-30T08:15:00+00:00',
        'expiry_notified_at' => '2026-11-20T09:00:00+00:00',
        'exposed_at' => '2026-11-21T10:00:00+00:00',
    ])->and(array_keys($observed))->toBe([
        'basis', 'is_owner', 'is_creator', 'is_revoker', 'public_id',
        'organisation_id', 'ceiling_principal_id', 'key_prefix', 'token_version', 'hash_algorithm', 'previous_key_prefix', 'previous_key_valid_until',
        'credential_kind', 'oauth_client_id', 'owner_principal_id', 'expiry_notified_at', 'last_used_at',
        'last_used_ip', 'last_used_user_agent', 'last_rotated_at', 'exposed_at', 'exposure_source',
        'revoked_at', 'revocation_reason', 'revocation_note', 'created_at', 'updated_at',
    ]);

    foreach ([...$provided, ...$observed] as $value) {
        expect($value === null || is_scalar($value))->toBeTrue();
    }

    foreach (['previous_key_valid_until', 'created_at', 'updated_at'] as $column) {
        expect($observed[$column])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/');
    }
});

it('X6: shows a credential the subject created or revoked for another user only as a reference', function (): void {
    [$fixture, $subject] = seededExportSubject();
    $other = $fixture->makePerson();
    $fixture->seed($other, null);
    DB::table('api_keys')->where('public_id', $other->publicIds[1])->update([
        'created_by' => $subject->userId,
        'revoked_by' => null,
        'revoked_at' => '2026-11-29 10:00:00',
        // Fixed values: the fixture's random IPs (one /24) can repeat between people.
        'last_used_ip' => '198.51.100.250',
        'last_used_user_agent' => 'other-person-agent',
    ]);

    $export = exportFor($subject);
    $encoded = json_encode($export, JSON_THROW_ON_ERROR);

    expect($export['api_keys']['rows'][2])->toBe([
        'basis' => 'observed',
        'is_owner' => false,
        'is_creator' => true,
        'is_revoker' => false,
        'public_id' => $other->publicIds[1],
        'credential_kind' => 'oauth_grant',
        'created_at' => $export['api_keys']['rows'][2]['created_at'],
        'revoked_at' => '2026-11-29T10:00:00+00:00',
    ]);

    foreach ([...$other->identifiers, $other->publicIds[0]] as $otherValue) {
        expect($encoded)->not->toContain($otherValue);
    }

    // Short values (a random IP, a user ID) can be substrings of the subject's own: compare whole values.
    $exportedValues = [];
    array_walk_recursive($export, static function (mixed $value) use (&$exportedValues): void {
        $exportedValues[] = (string) $value;
    });

    foreach (['198.51.100.250', 'other-person-agent', $other->userId] as $otherValue) {
        expect($exportedValues)->not->toContain($otherValue);
    }
});

it('X7: never touches the cache and lists the cache stores empty', function (): void {
    [, $subject] = seededExportSubject();
    // Any call on this store fails the test: the export must not read, expire or delete entries.
    $untouchable = Mockery::mock(Store::class);
    Cache::extend('export-untouchable', fn () => Cache::repository($untouchable));
    config()->set('cache.stores.export-untouchable', ['driver' => 'export-untouchable']);
    config()->set('cache.default', 'export-untouchable');
    config()->set('api-keys.cache_store', 'export-untouchable');
    Event::fake();

    $export = exportFor($subject);

    expect(array_keys($export))->toBe(['api_keys', 'cache:export-untouchable'])
        ->and($export['cache:export-untouchable'])->toBe(['basis' => ApiKeysExporter::OBSERVED, 'rows' => []])
        ->and($export['api_keys']['rows'])->toHaveCount(2);
    Event::assertNothingDispatched();
});

it('X8: decides ownership on the current rows, never on snapshot UUIDs', function (): void {
    [$fixture, $subject] = seededExportSubject();
    $newOwner = $fixture->makePerson();
    $keyPublicId = $subject->publicIds[1];
    // The key moved to another principal after the snapshot; the subject still created it.
    DB::table('api_keys')->where('public_id', $keyPublicId)->update(['owner_principal_id' => $newOwner->publicIds[0], 'revoked_by' => null]);
    $staleMarker = 'api-keys:v1:legacy-format-warning:'.(string) Str::uuid().':'.ErasureTestCase::LEGACY_CUTOFF;
    Cache::forever($staleMarker, 'sent');

    $export = exportFor($subject);

    expect($export['api_keys']['rows'])->toHaveCount(1)
        ->and($export['api_keys']['rows'][0])->toBe([
            'basis' => 'observed',
            'is_owner' => false,
            'is_creator' => true,
            'is_revoker' => false,
            'public_id' => $keyPublicId,
            'credential_kind' => 'oauth_grant',
            'created_at' => $export['api_keys']['rows'][0]['created_at'],
            'revoked_at' => null,
        ])
        ->and($export['cache:'.config('api-keys.cache_store')]['rows'])->toBe([])
        ->and($export['cache:array']['rows'])->toBe([])
        ->and(json_encode($export, JSON_THROW_ON_ERROR))->not->toContain($subject->otherPersonalValues[0]);
});

it('treats a row the repository calls owned but another principal owns as a reference', function (): void {
    app()->instance(ApiKeyExportRepositoryContract::class, new class implements ApiKeyExportRepositoryContract
    {
        public function exportForUser(string $userId, string $userPublicId, array $publicIds, ?string $organisationId = null): array
        {
            return ['owned' => [
                ['id' => 1, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000a', 'owner_principal_id' => '0195d7a4-6bd6-7000-8000-0000000000ff', 'created_by' => null, 'last_used_ip' => '198.51.100.7'],
                ['id' => 2, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000b', 'owner_principal_id' => '0195d7a4-6bd6-7000-8000-0000000000ff', 'created_by' => $userId, 'last_used_ip' => '198.51.100.8'],
                ['id' => 3, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000c', 'owner_principal_id' => strtoupper($publicIds[0]), 'last_used_ip' => '198.51.100.9'],
                ['id' => 4, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000d', 'owner_principal_id' => strtolower($publicIds[1]), 'last_used_ip' => '198.51.100.10'],
                ['id' => 5, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000e', 'owner_principal_id' => $userPublicId, 'last_used_ip' => '198.51.100.11'],
                ['id' => 6, 'public_id' => '0195d7a4-6bd6-7000-8000-00000000000f', 'owner_principal_id' => '0195d7a4-6bd6-7000-8000-0000000000ff', 'revoked_by' => (int) $userId, 'last_used_ip' => '198.51.100.12'],
            ], 'attributed' => []];
        }
    });

    // UUIDs compare case-insensitively on both sides.
    $rows = app(ApiKeysExporter::class)->export('42', '0195d7a4-6bd6-7000-8000-000000000001', [
        '0195d7a4-6bd6-7000-8000-0000000000aa',
        '0195D7A4-6BD6-7000-8000-0000000000BB',
    ])['api_keys']['rows'];

    expect(array_column($rows, 'is_owner', 'public_id'))->toBe([
        '0195d7a4-6bd6-7000-8000-00000000000c' => true,
        '0195d7a4-6bd6-7000-8000-00000000000d' => true,
        '0195d7a4-6bd6-7000-8000-00000000000e' => true,
        '0195d7a4-6bd6-7000-8000-00000000000b' => false,
        '0195d7a4-6bd6-7000-8000-00000000000f' => false,
    ])->and(array_column($rows, 'last_used_ip'))->toBe(['198.51.100.9', '198.51.100.10', '198.51.100.11']);
});

it('exports usage only when the adapter can establish current ownership', function (): void {
    $userId = '42';
    $userPublicId = '0195d7a4-6bd6-7000-8000-000000000001';
    $directlyOwnedKey = '0195d7a4-6bd6-7000-8000-00000000000a';
    $unownedKey = '0195d7a4-6bd6-7000-8000-00000000000b';
    $createdKey = '0195d7a4-6bd6-7000-8000-00000000000c';
    $malformedOwnerKey = '0195d7a4-6bd6-7000-8000-00000000000d';
    $repository = Mockery::mock(ApiKeyExportRepositoryContract::class);
    $repository->expects('exportForUser')->with($userId, $userPublicId, [$unownedKey], null)->andReturn([
        'owned' => [
            ['public_id' => $directlyOwnedKey, 'last_used_ip' => '198.51.100.1'],
            ['public_id' => $unownedKey, 'owner_principal_id' => null, 'last_used_ip' => '198.51.100.2'],
            ['public_id' => $createdKey, 'owner_principal_id' => null, 'created_by' => $userId, 'last_used_ip' => '198.51.100.3', 'last_used_user_agent' => 'Example client'],
            ['public_id' => $malformedOwnerKey, 'owner_principal_id' => 42, 'last_used_ip' => '198.51.100.4'],
        ],
        'attributed' => [],
    ]);

    $rows = (new ApiKeysExporter($repository))->export($userId, $userPublicId, [$unownedKey])['api_keys']['rows'];

    expect(array_column($rows, 'public_id'))->toBe([$directlyOwnedKey, $directlyOwnedKey, $createdKey])
        ->and($rows[1])->toMatchArray(['is_owner' => true, 'last_used_ip' => '198.51.100.1'])
        ->and($rows[2])->toMatchArray(['basis' => 'observed', 'is_owner' => false, 'is_creator' => true])
        ->not->toHaveKey('last_used_ip')
        ->not->toHaveKey('last_used_user_agent');
});

it('X9: refuses invalid input without echoing it', function (array $arguments, string $exception, string $message): void {
    expect(fn () => app(ApiKeysExporter::class)->export(...$arguments))->toThrow($exception, $message);
})->with([
    'user public id' => [['export-user', 'not-a-uuid'], InvalidArgumentException::class, 'Export public IDs must be UUIDs.'],
    'snapshot public id' => [['export-user', '0195d7a4-6bd6-7000-8000-000000000001', ['secret@example.com']], InvalidArgumentException::class, 'Export public IDs must be UUIDs.'],
    'malformed organisation' => [['export-user', '0195d7a4-6bd6-7000-8000-000000000001', [], 'secret@example.com'], InvalidArgumentException::class, 'The export organisation ID must be a lowercase UUID.'],
    'uppercase organisation' => [['export-user', '0195d7a4-6bd6-7000-8000-000000000001', [], '0195D7A4-6BD6-7000-8000-000000000002'], InvalidArgumentException::class, 'The export organisation ID must be a lowercase UUID.'],
]);

it('exports only the requested organisation, using credential rows even when the parent is gone', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $thirdParty = $fixture->makePerson();
    $outside = $fixture->makePerson();
    $organisationId = (string) Str::uuid();
    $fixture->seed($subject, $organisationId);
    $fixture->seed($subject, (string) Str::uuid());
    $fixture->seed($thirdParty, $organisationId);
    $fixture->seed($outside, null);
    DB::table('api_keys')->whereIn('public_id', [$thirdParty->publicIds[1], $outside->publicIds[1]])->update(['created_by' => $subject->userId]);

    $rows = app(ApiKeysExporter::class)->export($subject->userId, $subject->userPublicId, $subject->publicIds, $organisationId)['api_keys']['rows'];

    expect(array_column($rows, 'public_id'))->toBe([$subject->publicIds[1], $subject->publicIds[1], $thirdParty->publicIds[1]])
        ->and($rows[1])->toMatchArray(['organisation_id' => $organisationId, 'ceiling_principal_id' => ErasureTestCase::FIXTURE_CEILING])
        ->and($rows[2])->not->toHaveKey('ceiling_principal_id')
        ->and(exportFor($subject)['api_keys']['rows'])->toHaveCount(6);
});

it('drops out-of-scope rows even when an adapter returns them and propagates an unsupported scope', function (): void {
    $organisationId = '0195d7a4-6bd6-7000-8000-000000000002';
    $repository = Mockery::mock(ApiKeyExportRepositoryContract::class);
    $userPublicId = '0195d7a4-6bd6-7000-8000-000000000001';
    $repository->shouldReceive('exportForUser')->once()->with('42', $userPublicId, [], $organisationId)->andReturn([
        'owned' => [['public_id' => $userPublicId], ['public_id' => $userPublicId, 'organisation_id' => strtoupper($organisationId)]],
        'attributed' => [['public_id' => $userPublicId, 'created_by' => '42']],
    ]);
    $repository->shouldReceive('exportForUser')->once()->with('42', $userPublicId, [], $organisationId)->andThrow(OrganisationScopeUnsupportedException::class);
    $exporter = new ApiKeysExporter($repository);

    expect($exporter->export('42', $userPublicId, [], $organisationId)['api_keys']['rows'])->toBe([])
        ->and(fn () => $exporter->export('42', $userPublicId, [], $organisationId))->toThrow(OrganisationScopeUnsupportedException::class);
});

it('redacts database and row-shape failures', function (string $failure, string $message): void {
    [, $subject] = seededExportSubject();

    match ($failure) {
        'database' => DB::connection()->beforeExecuting(static function (string $query) use ($subject): void {
            if (! str_starts_with($query, 'select')) {
                return;
            }

            throw new QueryException('api_keys_erasure', $query, [$subject->userId], new RuntimeException($subject->identifiers[0]));
        }),
        'timestamp' => app()->instance(ApiKeyExportRepositoryContract::class, new class($subject->identifiers[0]) implements ApiKeyExportRepositoryContract
        {
            public function __construct(private readonly string $personalValue) {}

            public function exportForUser(string $userId, string $userPublicId, array $publicIds, ?string $organisationId = null): array
            {
                return ['owned' => [['id' => 1, 'public_id' => $userPublicId, 'last_used_at' => $this->personalValue]], 'attributed' => []];
            }
        }),
        'row' => app()->instance(ApiKeyExportRepositoryContract::class, new class implements ApiKeyExportRepositoryContract
        {
            public function exportForUser(string $userId, string $userPublicId, array $publicIds, ?string $organisationId = null): array
            {
                return ['owned' => [['id' => 1, 'owner_principal_id' => $userPublicId]], 'attributed' => []];
            }
        }),
    };

    expect(fn () => exportFor($subject))->toThrow(function (RuntimeException $exception) use ($message, $subject): void {
        expect($exception->getMessage())->toBe($message)
            ->and($exception->getMessage())->not->toContain($subject->identifiers[0])
            ->and($exception->getPrevious())->toBeNull();
    });
})->with([
    'database' => ['database', 'API key export could not read its database rows.'],
    'timestamp' => ['timestamp', 'API key export found a malformed timestamp.'],
    'row' => ['row', 'API key export rows need their public_id column.'],
]);

it('normalises decoded product values and date objects to JSON scalars', function (): void {
    app()->instance(ApiKeyExportRepositoryContract::class, new class implements ApiKeyExportRepositoryContract
    {
        public function exportForUser(string $userId, string $userPublicId, array $publicIds, ?string $organisationId = null): array
        {
            return ['owned' => [[
                'id' => 7,
                'public_id' => '0195d7a4-6bd6-7000-8000-000000000007',
                'created_by' => (int) $userId,
                'revoked_by' => [$userId],
                'scopes' => ['posts:read'],
                'revocation_reason' => ApiKeyRevocationReasonEnum::Security,
                'expires_at' => new DateTimeImmutable('2027-01-01T01:00:00+01:00'),
                'last_used_at' => 1_798_761_600,
                'last_rotated_at' => '1798761600',
                'product_secret' => 'never exported',
            ]], 'attributed' => []];
        }
    });

    $rows = app(ApiKeysExporter::class)->export('42', '0195d7a4-6bd6-7000-8000-000000000001')['api_keys']['rows'];
    $relations = ['is_owner' => true, 'is_creator' => true, 'is_revoker' => false, 'public_id' => '0195d7a4-6bd6-7000-8000-000000000007'];

    expect($rows)->toBe([
        ['basis' => 'provided'] + $relations + [
            'scopes' => '["posts:read"]',
            'expires_at' => '2027-01-01T00:00:00+00:00',
        ],
        ['basis' => 'observed'] + $relations + [
            'last_used_at' => '2027-01-01T00:00:00+00:00',
            'last_rotated_at' => '2027-01-01T00:00:00+00:00',
            'revocation_reason' => 'security',
        ],
    ]);
});

it('characterises the legacy export parser for empty and relative timestamp strings', function (): void {
    $repository = new class implements ApiKeyExportRepositoryContract
    {
        public function exportForUser(string $userId, string $userPublicId, array $publicIds, ?string $organisationId = null): array
        {
            return ['owned' => [[
                'public_id' => '0195d7a4-6bd6-7000-8000-000000000007',
                'last_used_at' => '',
                'revoked_at' => 'tomorrow',
            ]], 'attributed' => []];
        }
    };
    $rows = (new ApiKeysExporter($repository))->export('42', '0195d7a4-6bd6-7000-8000-000000000001')['api_keys']['rows'];

    expect($rows[1]['last_used_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/')
        ->and($rows[1]['revoked_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T00:00:00\+00:00$/');
});
