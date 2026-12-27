<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyErasureRepositoryContract;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use Qiick\ApiKeys\Erasure\SubjectCacheService;
use Qiick\ApiKeys\Events\SubjectErasedEvent;
use Qiick\ApiKeys\Tests\Support\ErasureTestCase;
use Qiick\ApiKeys\Tests\Support\ReferenceErasureRepository;

require_once __DIR__.'/Support/ErasureFixture.php';
require_once __DIR__.'/Support/ErasurePerson.php';

it('runs on the database engine requested by the erasure matrix', function (): void {
    expect(DB::connection()->getDriverName())->toBe(getenv('API_KEYS_ERASURE_DB_ENGINE') ?: 'sqlite');
});

it('clears owned credential caches quietly at the outer commit and preserves third-party credentials', function (): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $other = $fixture->makePerson();
    $fixture->seed($subject, null);
    $fixture->seed($other, null);

    $otherKey = DB::table('api_keys')->where('public_id', $other->publicIds[1]);
    $otherKey->update(['created_by' => $subject->userId, 'revoked_by' => $subject->userId, 'revocation_note' => $subject->identifiers[0]]);

    $leaseKey = 'api-keys:v1:legacy-format-warning:'.$subject->publicIds[1].':'.ErasureTestCase::LEGACY_CUTOFF.':lease';
    expect(Cache::lock($leaseKey, 900)->get())->toBeTrue();

    Event::fake([SubjectErasedEvent::class, CacheHit::class, CacheMissed::class, KeyForgotten::class]);
    $eraser = app(ApiKeysEraser::class);
    $connection = DB::connection();
    $connection->beginTransaction();
    $report = $eraser->erase($subject->userId, $subject->userPublicId, 'delete', $subject->publicIds, $subject->identifiers);

    expect($report->toArray())->toBe([
        'package' => 'qiick/laravel-api-keys',
        'mode' => 'delete',
        'dry_run' => false,
        'stores' => [
            'api_keys' => ['deleted' => 1, 'anonymised' => 1, 'kept' => 0, 'reason' => null],
            'cache:'.config('api-keys.cache_store') => ['deleted' => 9, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
            'cache:array' => ['deleted' => 1, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
        ],
    ])->and($report->changed())->toBe(12);
    Event::assertNotDispatched(SubjectErasedEvent::class);
    expect(Cache::lock($leaseKey, 900)->get())->toBeFalse();

    $connection->commit();

    Event::assertDispatchedOnce(SubjectErasedEvent::class);
    Event::assertNotDispatched(CacheHit::class);
    Event::assertNotDispatched(CacheMissed::class);
    Event::assertNotDispatched(KeyForgotten::class);
    expect(Cache::lock($leaseKey, 900)->get())->toBeTrue();
    expect(DB::table('users')->where('id', $subject->userId)->exists())->toBeTrue()
        ->and($otherKey->first())->created_by->toBeNull()->revoked_by->toBeNull()->revocation_note->toBeNull();

    foreach ($fixture->cacheKeys($other) as $store => $keys) {
        foreach ($keys as $key) {
            expect(Cache::store($store)->has($key))->toBeTrue();
        }
    }
});

it('uses the default attempt store when none is configured and counts cache values once', function (): void {
    $store = Mockery::mock(ArrayStore::class)->makePartial();
    Cache::extend('erasure-shared', fn () => Cache::repository($store));
    config()->set('cache.stores.erasure-shared', ['driver' => 'erasure-shared']);
    config()->set('cache.default', 'erasure-shared');
    config()->set('api-keys.cache_store', null);
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);
    $marker = 'api-keys:v1:legacy-format-warning:'.$subject->publicIds[1].':'.ErasureTestCase::LEGACY_CUTOFF;
    $store->shouldReceive('forget')->with($marker)->once()->passthru();
    DB::table('api_keys')->where('public_id', $subject->publicIds[1])->update([
        'owner_principal_id' => $subject->userPublicId,
        'expiry_notice_claimed_at' => now(),
        'last_used_at' => now(),
        'revocation_reason' => 'manual',
    ]);

    $eraser = app(ApiKeysEraser::class);
    $report = $eraser->erase($subject->userId, $subject->userPublicId, 'anonymise');

    expect($report->stores)->toBe([
        'api_keys' => ['deleted' => 0, 'anonymised' => 1, 'kept' => 0, 'reason' => null],
        'cache:erasure-shared' => ['deleted' => 9, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
    ])->and($store->all())->toBe([]);

    $tombstone = DB::table('api_keys')->sole();
    expect($tombstone->credential_kind)->toBe('api_key')
        ->and($tombstone->oauth_client_id)->toBeNull()
        ->and($tombstone->key_prefix)->toHaveLength(32)
        ->and($tombstone->previous_key_valid_until)->toBeNull()
        ->and($tombstone->expiry_notice_claimed_at)->toBeNull()
        ->and($tombstone->last_used_at)->toBeNull()
        ->and($tombstone->revocation_reason)->toBe('owner');
});

it('preserves third-party text and clears only matching attribution', function (string $mode, ?string $attributionColumn): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $other = $fixture->makePerson();
    $fixture->seed($other, null);
    $key = DB::table('api_keys')->where('public_id', $other->publicIds[1]);
    $displayName = 'Reporting service';
    $key->update([
        'name' => $displayName,
        'description' => 'Monthly report export',
        'metadata' => json_encode([
            'labels' => ['reporting'],
            'notifications' => ['enabled' => true],
        ], JSON_THROW_ON_ERROR),
        'revocation_note' => 'Credential retired',
    ]);

    if ($attributionColumn !== null) {
        $key->update([$attributionColumn => $subject->userId]);
    }

    $before = $key->sole();
    $repository = new ReferenceErasureRepository;
    $erase = fn (bool $isDryRun) => $repository->connection()->transaction(fn () => $repository->eraseForUser(
        $subject->userId,
        $subject->userPublicId,
        $mode,
        $subject->publicIds,
        identifiers: [$displayName],
        isDryRun: $isDryRun,
    ));

    $preview = $erase(true);
    expect($key->sole())->toEqual($before);

    if ($attributionColumn !== null) {
        $before->{$attributionColumn} = null;
    }

    if ($attributionColumn === 'revoked_by') {
        $before->revocation_note = null;
    }

    expect($erase(false))->toBe($preview)
        ->and($preview)->toBe(['deleted' => 0, 'anonymised' => $attributionColumn === null ? 0 : 1, 'keyIdsByPublicId' => []])
        ->and($key->sole())->toEqual($before)
        ->and($erase(false)['anonymised'])->toBe(0);
})->with(['delete', 'anonymise'])->with(['unlinked' => [null], 'creator' => ['created_by'], 'revoker' => ['revoked_by']]);

it('passes an empty identifier list to a legacy adapter', function (): void {
    $repository = Mockery::mock(ApiKeyErasureRepositoryContract::class);
    $userPublicId = (string) Str::uuid();
    $publicIds = [(string) Str::uuid()];
    $repository->allows('connection')->andReturn(DB::connection());
    $repository->expects('eraseForUser')
        ->with('subject', $userPublicId, 'delete', $publicIds, [], true, null)
        ->andReturn(['deleted' => 0, 'anonymised' => 0, 'keyIdsByPublicId' => []]);
    $repository->expects('keyIdsFromSnapshot')->with($userPublicId, null)->andReturn([]);

    (new ApiKeysEraser($repository))->erase(
        'subject',
        $userPublicId,
        'delete',
        $publicIds,
        ['person@example.test', '192.0.2.1', 'Display Name', 'username'],
        dryRun: true,
    );
});

it('lists each cache entry once when the row, its internal ID and the snapshot name the same key', function (): void {
    $keyPublicId = (string) Str::uuid();

    foreach (SubjectCacheService::byStore([$keyPublicId => $keyPublicId], [$keyPublicId]) as $keys) {
        expect($keys)->toHaveCount(10)->toBe(array_values(array_unique($keys)));
    }
});

it('selects a credential by its trusted key UUID independently of the current owner', function (): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $owner = $fixture->makePerson();
    $fixture->seed($owner, null);
    $keyPublicId = $owner->publicIds[1];
    $key = DB::table('api_keys')->where('public_id', $keyPublicId);

    $report = app(ApiKeysEraser::class)->erase($subject->userId, $subject->userPublicId, 'delete', [$keyPublicId]);

    expect($report->stores['api_keys']['deleted'])->toBe(1)
        ->and($key->exists())->toBeFalse();
});

it('redacts whole verified identifiers only on keys linked to the subject', function (): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $other = $fixture->makePerson();
    $unlinkedOwner = $fixture->makePerson();
    $fixture->seed($other, null);
    $fixture->seed($unlinkedOwner, null);
    $email = 'report~team@example.test';
    $ip = '192.0.2.1';
    $ipv6 = '2001:DB8::5';
    $principalUuid = $subject->publicIds[0];
    $keyUuid = $subject->publicIds[1];
    $name = 'Quarterly reporting';
    $accent = "\u{0301}";
    $partialEmails = ["Cafe{$accent}{$email}", "{$email}{$accent}"];
    $partialUuids = ["copy-{$principalUuid}", "{$keyUuid}-copy", "Cafe{$accent}{$keyUuid}", "{$keyUuid}{$accent}"];
    $metadata = [
        'labels' => ['Owner '.$principalUuid, ['key' => $keyUuid, 'subject' => $subject->userPublicId, 'name' => $name, 'count' => 3]],
        'references' => ["/users/{$principalUuid}", "user={$keyUuid}", "'{$keyUuid}'", "{{$keyUuid}}", "#{$keyUuid}", "users.{$principalUuid}.archive"],
        'partial_emails' => $partialEmails,
        'partial_uuids' => $partialUuids,
        $email => 'Verified contact',
        'groups' => (object) [0 => 'reporting'],
        'ratio' => 2.0,
    ];
    $text = [
        'name' => $name.' '.strtoupper($email),
        'description' => "ip={$ip}, {$ipv6}. Keep 192.0.2.10, ::ffff:{$ip}, 2001:DB8::50, x{$email}, {$email}.local, and copy-{$principalUuid}.",
        'revocation_note' => "Backfill contact:{$email}",
        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
    ];
    $linkedKey = DB::table('api_keys')->where('public_id', $other->publicIds[1]);
    $unlinkedKey = DB::table('api_keys')->where('public_id', $unlinkedOwner->publicIds[1]);
    $linkedKey->update($text + ['created_by' => $subject->userId]);
    $unlinkedKey->update($text);
    $before = $unlinkedKey->sole();
    $erase = fn (bool $dryRun) => app(ApiKeysEraser::class)->erase(
        $subject->userId,
        $subject->userPublicId,
        'anonymise',
        $subject->publicIds,
        [$email, $ip, strtolower($ipv6), $name],
        dryRun: $dryRun,
    );

    $linkedBefore = $linkedKey->sole();
    $preview = $erase(true);
    expect($linkedKey->sole())->toEqual($linkedBefore);

    expect($erase(false)->stores)->toBe($preview->stores)
        ->and($preview->stores['api_keys']['anonymised'])->toBe(1)
        ->and($unlinkedKey->sole())->toEqual($before);
    $redacted = $linkedKey->sole();
    $redactedMetadata = json_decode($redacted->metadata, true, flags: JSON_THROW_ON_ERROR);
    expect($redacted->name)->toBe($name.' *')
        ->and($redacted->description)->toBe("ip=*, *. Keep 192.0.2.10, ::ffff:{$ip}, 2001:DB8::50, x{$email}, {$email}.local, and copy-{$principalUuid}.")
        ->and($redacted->revocation_note)->toBe('Backfill contact:*')
        ->and($redacted->created_by)->toBeNull()
        ->and($redactedMetadata)->toEqual([
            'labels' => ['Owner *', ['key' => '*', 'subject' => '*', 'name' => $name, 'count' => 3]],
            'references' => ['/users/*', 'user=*', "'*'", '{*}', '#*', 'users.*.archive'],
            'partial_emails' => $partialEmails,
            'partial_uuids' => $partialUuids,
            'groups' => ['reporting'],
            'ratio' => 2.0,
        ])
        ->and($redactedMetadata['ratio'])->toBe(2.0)
        ->and($erase(false)->changed())->toBe(0);
});

it('finds warning markers by snapshot UUID even after the credential row has gone', function (): void {
    $keyPublicId = (string) Str::uuid();
    $marker = 'api-keys:v1:legacy-format-warning:'.$keyPublicId.':'.ErasureTestCase::LEGACY_CUTOFF;
    Cache::forever($marker, 'sent');

    $report = app(ApiKeysEraser::class)->erase('42', (string) Str::uuid(), 'delete', [$keyPublicId]);

    expect($report->changed())->toBe(1)->and(Cache::has($marker))->toBeFalse();
});

it('erases only the selected boundary and unlinks its ceiling before principal cleanup', function (string $mode): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $thirdParty = $fixture->makePerson();
    $outside = $fixture->makePerson();
    $organisationId = (string) Str::uuid();
    $otherOrganisationId = (string) Str::uuid();
    $fixture->seed($subject, $otherOrganisationId);
    $fixture->seed($subject, $organisationId);
    $fixture->seed($thirdParty, $organisationId);
    $fixture->seed($outside, null);
    $owned = DB::table('api_keys')->where('organisation_id', $organisationId)->where('owner_principal_id', $subject->publicIds[0]);
    $outsideKey = DB::table('api_keys')->where('public_id', $outside->publicIds[1]);
    $outsideKey->update(['revoked_by' => $subject->userId, 'description' => $subject->identifiers[0]]);
    $thirdPartyKey = DB::table('api_keys')->where('public_id', $thirdParty->publicIds[1]);
    $thirdPartyKey->update(['created_by' => $subject->userId]);

    $ceilingPrincipalId = (string) Str::uuid();
    $ceiling = DB::table('principals')->where('id', $ceilingPrincipalId);
    $ceiling->insert(['id' => $ceilingPrincipalId]);
    $owned->update(['ceiling_principal_id' => $ceilingPrincipalId]);
    $ownedKeyId = $owned->value('id');
    $before = DB::table('api_keys')->where('organisation_id', $otherOrganisationId)->first();
    $outsideBefore = $outsideKey->first();

    $eraser = app(ApiKeysEraser::class);
    $preview = $eraser->erase(...$subject->arguments($mode, $organisationId, isDryRun: true));
    expect($owned->value('ceiling_principal_id'))->toBe($ceilingPrincipalId);
    $report = $eraser->erase(...$subject->arguments($mode, $organisationId));

    expect($report->stores)->toBe($preview->stores)
        ->and($report->stores['api_keys'])->toMatchArray(['deleted' => $mode === 'delete' ? 1 : 0, 'anonymised' => $mode === 'delete' ? 1 : 2])
        ->and($thirdPartyKey->value('created_by'))->toBeNull()
        ->and($outsideKey->first())->toEqual($outsideBefore)
        ->and(DB::table('api_keys')->where('organisation_id', $otherOrganisationId)->first())->toEqual($before)
        ->and($ceiling->delete())->toBe(1)
        ->and($eraser->erase(...$subject->arguments($mode, $organisationId))->changed())->toBe(0);

    if ($mode === 'anonymise') {
        $tombstone = DB::table('api_keys')->where('id', $ownedKeyId)->sole();
        expect($tombstone->organisation_id)->toBe($organisationId)
            ->and($tombstone->ceiling_principal_id)->toBeNull()
            ->and($tombstone->revoked_at)->not->toBeNull();
    }

    foreach ($fixture->cacheKeys($subject) as $store => $keys) {
        foreach ($keys as $key) {
            expect(Cache::store($store)->has($key))->toBeTrue();
        }
    }
})->with(['delete', 'anonymise']);

it('uses only the selected boundary snapshot when retrying cache cleanup', function (): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $organisationId = (string) Str::uuid();
    $otherOrganisationId = (string) Str::uuid();
    $fixture->seed($subject, $organisationId);
    $keyPublicId = $subject->publicIds[1];
    $key = DB::table('api_keys')->where('public_id', $keyPublicId);
    $keyId = $key->value('id');
    $key->delete();

    app()->instance(ApiKeyErasureRepositoryContract::class, new ReferenceErasureRepository(
        keyIdsByOrganisation: [$organisationId => [$subject->userPublicId => [$keyPublicId => $keyId]]],
    ));
    $eraser = app(ApiKeysEraser::class);

    expect($eraser->erase(...$subject->arguments('delete', $otherOrganisationId))->changed())->toBe(0)
        ->and($eraser->erase(...$subject->arguments('delete', $organisationId))->changed())->toBe(10);
});

it('refuses malformed organisation IDs before touching stored data', function (string $organisationId): void {
    $repository = Mockery::mock(ApiKeyErasureRepositoryContract::class);
    $repository->shouldNotReceive('connection');

    expect(fn () => (new ApiKeysEraser($repository))->erase('erasure-user', (string) Str::uuid(), 'delete', organisationId: $organisationId))
        ->toThrow(InvalidArgumentException::class, 'The erasure organisation ID must be a lowercase UUID.');
})->with(['private-value@example.test', '0195D7A4-6BD6-7000-8000-000000000001']);

it('reports both stores when there is no data and legacy warnings are disabled', function (): void {
    config()->set('api-keys.legacy.accept_until', null);

    $report = app(ApiKeysEraser::class)->erase('42', (string) Str::uuid(), 'delete');

    expect(array_keys($report->stores))->toBe(['api_keys', 'cache:'.config('api-keys.cache_store'), 'cache:array'])
        ->and($report->changed())->toBe(0);
});

it('erases counters named after the internal ID, and those left in the default store by an earlier configuration', function (string $store, string $bucketId): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);
    $keyId = DB::table('api_keys')->where('public_id', $subject->publicIds[1])->value('id');
    $cache = Cache::store($store === 'default' ? Cache::getDefaultDriver() : config('api-keys.cache_store'));
    $counter = 'api-keys:v1:key:'.($bucketId === 'internal' ? $keyId : $subject->publicIds[1]).':month';
    $cache->putMany([$counter => 7, $counter.':timer' => now()->addDay()->getTimestamp()], 86_400);

    app(ApiKeysEraser::class)->erase(...$subject->arguments('delete'));

    expect($cache->get($counter))->toBeNull()
        ->and($cache->get($counter.':timer'))->toBeNull();
})->with(['default', 'dedicated'])->with(['internal', 'public']);

it('retries an incomplete cache cleanup using the original identities from the product snapshot', function (string $mode): void {
    $store = Mockery::mock(ArrayStore::class)->makePartial();
    Cache::extend('erasure-retry', fn () => Cache::repository($store));
    config()->set('cache.stores.erasure-retry', ['driver' => 'erasure-retry']);
    config()->set('api-keys.cache_store', 'erasure-retry');
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);
    $keyPublicId = $subject->publicIds[1];
    $key = DB::table('api_keys')->where('public_id', $keyPublicId);
    $keyId = $key->value('id');
    $monthBucket = 'api-keys:v1:key:'.$keyPublicId.':month';
    $store->shouldReceive('forget')->with($monthBucket)->once()->andReturnFalse();
    $store->shouldReceive('forget')->with($monthBucket)->passthru();
    Event::fake([SubjectErasedEvent::class]);

    $erase = fn () => app(ApiKeysEraser::class)->erase(...$subject->arguments($mode));
    expect($erase)->toThrow(RuntimeException::class, 'API key erasure could not forget its cache entries.');
    Event::assertNotDispatched(SubjectErasedEvent::class);
    expect($key->exists())->toBeFalse()->and($store->get($monthBucket))->toBe(1);

    app()->instance(ApiKeyErasureRepositoryContract::class, new ReferenceErasureRepository([
        $subject->userPublicId => [$keyPublicId => $keyId],
    ]));
    $retryArguments = $subject->arguments($mode);
    $retryArguments['publicIds'] = [];
    $report = app(ApiKeysEraser::class)->erase(...$retryArguments);

    expect($report->changed())->toBe(6)
        ->and($store->get($monthBucket))->toBeNull()
        ->and($store->get($monthBucket.':timer'))->toBeNull();
    Event::assertDispatchedOnce(SubjectErasedEvent::class);
})->with(['delete', 'anonymise']);

it('redacts database and cache read failures before returning them to the product', function (bool $isDatabaseFailure): void {
    $fixture = require __DIR__.'/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);

    if ($isDatabaseFailure) {
        DB::connection()->beforeExecuting(static function (string $query) use ($subject): void {
            if (str_starts_with($query, 'delete')) {
                throw new QueryException('api_keys_erasure', $query, [$subject->userId], new RuntimeException($subject->identifiers[0]));
            }
        });
    } else {
        $store = Mockery::mock(ArrayStore::class);
        $store->shouldReceive('many')->andThrow(new RuntimeException($subject->userPublicId));
        Cache::extend('erasure-unavailable', fn () => Cache::repository($store));
        config()->set('cache.stores.erasure-unavailable', ['driver' => 'erasure-unavailable']);
        config()->set('api-keys.cache_store', 'erasure-unavailable');
    }

    $erase = fn () => app(ApiKeysEraser::class)->erase(...$subject->arguments('delete'));
    $message = $isDatabaseFailure
        ? 'API key erasure could not complete its database operation.'
        : 'API key erasure could not inspect its cache entries.';

    expect($erase)->toThrow(function (RuntimeException $exception) use ($message): void {
        expect($exception->getMessage())->toBe($message)->and($exception->getPrevious())->toBeNull();
    })->and(DB::table('api_keys')->where('public_id', $subject->publicIds[1])->exists())->toBeTrue();
})->with([true, false]);

it('also erases the permanent beta-prefix warning marker', function (): void {
    $keyPublicId = (string) Str::uuid();
    $betaMarker = 'api-keys:legacy-format-warning:'.$keyPublicId.':'.ErasureTestCase::LEGACY_CUTOFF;
    $marker = 'api-keys:v1:legacy-format-warning:'.$keyPublicId.':'.ErasureTestCase::LEGACY_CUTOFF;
    Cache::forever($betaMarker, 'sent');
    Cache::forever($marker, 'sent');

    $report = app(ApiKeysEraser::class)->erase('42', (string) Str::uuid(), 'delete', [strtoupper($keyPublicId)]);

    expect($report->changed())->toBe(2)
        ->and(Cache::has($betaMarker))->toBeFalse()
        ->and(Cache::has($marker))->toBeFalse();
});

it('keeps database concurrency failures safe to report inside an outer transaction', function (): void {
    $connection = DB::connection();
    $repository = Mockery::mock(ApiKeyErasureRepositoryContract::class);
    $repository->allows('connection')->andReturn($connection);
    $repository->expects('eraseForUser')->andThrow(new DeadlockException('sensitive database diagnostics', 40001));
    $eraser = new ApiKeysEraser($repository);

    expect(fn () => $connection->transaction(fn () => $eraser->erase('subject', (string) Str::uuid(), 'delete')))
        ->toThrow(function (DeadlockException $exception): void {
            expect($exception->getMessage())->toBe('API key erasure could not complete its database operation.')
                ->and($exception->getPrevious())->toBeNull()
                ->and($exception->getCode())->toBe(40001);
        });

    expect($connection->transactionLevel())->toBe(0);
});
