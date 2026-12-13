<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Enums\TokenMatchEnum;
use Qiick\ApiKeys\Testing\FixedEnvironment;
use Qiick\ApiKeys\Testing\FixedRandomSource;
use Qiick\ApiKeys\Tests\Support\ErasureTestCase;
use Qiick\ApiKeys\Tests\Support\ReferenceApiKeysSchema;
use Qiick\ApiKeys\TokenCodecService;

require_once __DIR__.'/../Erasure/Support/ErasureFixture.php';
require_once __DIR__.'/../Erasure/Support/ErasurePerson.php';

/**
 * The reference `api_keys` schema on the engine of the erasure matrix
 * (API_KEYS_ERASURE_DB_ENGINE; SQLite by default): no MySQL TIMESTAMP column,
 * which ends in 2038 and converts through the session time zone, and NO PAD
 * binary comparison for the case-exact identifiers.
 */
it('declares every date column as dateTime, never timestamp', function (): void {
    $blueprint = new Blueprint(Schema::getConnection(), 'api_keys');
    ReferenceApiKeysSchema::define($blueprint, 'mysql');
    $types = array_map(static fn ($column): string => $column->get('type'), $blueprint->getColumns());

    expect($types)->not->toContain('timestamp')->not->toContain('timestampTz')
        ->and(array_count_values($types)['dateTime'])->toBe(10);
});

it('documents no timestamp column type in docs/reference-schema.md', function (): void {
    $schemaRows = array_filter(
        file(__DIR__.'/../../docs/reference-schema.md', FILE_IGNORE_NEW_LINES) ?: [],
        static fn (string $line): bool => str_starts_with($line, '| `'),
    );
    $types = array_map(static fn (string $line): string => trim(explode('|', $line)[2]), $schemaRows);

    expect($types)->not->toBeEmpty();

    foreach ($types as $type) {
        expect(strtolower($type))->not->toContain('timestamp');
    }
});

it('stores no date column as a MySQL or MariaDB TIMESTAMP', function (): void {
    $driver = DB::connection()->getDriverName();

    if (! isset(ReferenceApiKeysSchema::BINARY_COLLATIONS_BY_DRIVER[$driver])) {
        expect($driver)->toBeIn(['sqlite', 'pgsql']);

        return;
    }

    expect(array_column(Schema::getColumns('api_keys'), 'type_name'))->not->toContain('timestamp');
});

it('gives the case-exact identifiers a NO PAD binary collation', function (): void {
    $driver = DB::connection()->getDriverName();
    $collationsByColumn = array_column(Schema::getColumns('api_keys'), 'collation', 'name');

    foreach (ReferenceApiKeysSchema::CASE_EXACT_COLUMNS as $column) {
        expect($collationsByColumn[$column])->toBe(ReferenceApiKeysSchema::BINARY_COLLATIONS_BY_DRIVER[$driver] ?? $collationsByColumn[$column]);
    }
});

it('finds a key prefix only by its exact bytes', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);
    $stored = DB::table('api_keys')->where('public_id', $subject->publicIds[1])->sole();
    DB::table('api_keys')->where('id', $stored->id)->update(['key_prefix' => 'ppp_live_AbCdEfGh']);

    foreach (['ppp_live_abcdefgh', 'PPP_LIVE_ABCDEFGH', 'ppp_live_AbCdEfGh '] as $nearMiss) {
        expect(DB::table('api_keys')->where('key_prefix', $nearMiss)->exists())->toBeFalse();
    }

    expect(DB::table('api_keys')->where('key_prefix', 'ppp_live_AbCdEfGh')->value('id'))->toBe($stored->id)
        ->and(DB::table('api_keys')->where('key_hash', strtoupper($stored->key_hash))->exists())->toBeFalse();
});

it('keeps created_at and updated_at non-null', function (): void {
    $nullableByColumn = array_column(Schema::getColumns('api_keys'), 'nullable', 'name');

    expect($nullableByColumn['created_at'])->toBeFalse()
        ->and($nullableByColumn['updated_at'])->toBeFalse();
});

it('requires the writer to persist both token metadata fields on insert', function (string $missingColumn): void {
    $row = [
        'public_id' => (string) Str::uuid(),
        'name' => 'Fixture key',
        'key_prefix' => 'tst_test_abcdefgh',
        'key_hash' => '$sha512$v=1$'.hash('sha512', 'schema-fixture'),
        'token_version' => 2,
        'hash_algorithm' => 'sha512',
        'owner_principal_id' => ErasureTestCase::FIXTURE_CEILING,
        'scopes' => '["items:read"]',
        'created_at' => '2026-12-01 12:00:00',
        'updated_at' => '2026-12-01 12:00:00',
    ];
    $incomplete = $row;
    unset($incomplete[$missingColumn]);

    expect(fn () => DB::transaction(fn () => DB::table('api_keys')->insert($incomplete)))
        ->toThrow(QueryException::class, $missingColumn);

    DB::table('api_keys')->insert($row);
    $stored = DB::table('api_keys')->where('public_id', $row['public_id'])->sole();

    expect((int) $stored->token_version)->toBe(2)
        ->and($stored->hash_algorithm)->toBe('sha512');
})->with(['token_version', 'hash_algorithm']);

it('indexes both boundary and ceiling and restricts hard deletion of a linked principal', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, (string) Str::uuid());
    $key = DB::table('api_keys')->where('public_id', $subject->publicIds[1]);
    $ceiling = DB::table('principals')->where('id', $key->value('ceiling_principal_id'));

    $indexedColumns = array_column(Schema::getIndexes('api_keys'), 'columns');
    expect($indexedColumns)->toContain(['organisation_id'], ['ceiling_principal_id'])
        ->and(fn () => $ceiling->delete())->toThrow(QueryException::class)
        ->and(fn () => $key->update(['ceiling_principal_id' => (string) Str::uuid()]))->toThrow(QueryException::class)
        ->and($key->update(['ceiling_principal_id' => null]))->toBe(1)
        ->and($ceiling->delete())->toBe(1);
});

it('keeps bearer prefixes and digests unique across organisations', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $other = $fixture->makePerson();
    $fixture->seed($subject, (string) Str::uuid());
    $fixture->seed($other, (string) Str::uuid());
    $firstKey = DB::table('api_keys')->where('public_id', $subject->publicIds[1])->sole();
    $otherKey = DB::table('api_keys')->where('public_id', $other->publicIds[1]);

    expect(fn () => $otherKey->update(['key_prefix' => $firstKey->key_prefix]))->toThrow(QueryException::class)
        ->and(fn () => $otherKey->update(['key_hash' => $firstKey->key_hash]))->toThrow(QueryException::class);
});

it('stores a tagged digest the size of a future SHA-512 one in both digest slots, byte for byte', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    $subject = $fixture->makePerson();
    $fixture->seed($subject, null);
    $stored = DB::table('api_keys')->where('public_id', $subject->publicIds[1])->sole();
    // 140 characters: room the 255-character columns keep for the next algorithm tag.
    $widestDigest = '$sha512$v=1$'.str_repeat('ab', 64);
    DB::table('api_keys')->where('id', $stored->id)->update(['key_hash' => $widestDigest, 'previous_key_hash' => $widestDigest]);

    $reread = DB::table('api_keys')->where('id', $stored->id)->sole();

    expect($reread->key_hash)->toBe($widestDigest)
        ->and($reread->previous_key_hash)->toBe($widestDigest);
});

it('finds a legacy and a tagged row by digest in one indexed query, and both authenticate', function (): void {
    $fixture = require __DIR__.'/../Erasure/fixture.php';
    // One key per seeded person: two people give the legacy and the tagged row.
    $fixture->seed($fixture->makePerson(), null);
    $fixture->seed($fixture->makePerson(), null);
    $codecSeededWith = static fn (string $seed): TokenCodecService => new TokenCodecService('tst', new FixedEnvironment(TokenEnvironmentEnum::Test), new FixedRandomSource($seed));
    $codec = $codecSeededWith(str_repeat("\x01", 64));
    $legacyToken = $codec->issue();
    $taggedToken = $codecSeededWith(str_repeat("\x02", 64))->issue();
    [$legacyRowId, $taggedRowId] = DB::table('api_keys')->orderBy('id')->limit(2)->pluck('public_id')->all();
    DB::table('api_keys')->where('public_id', $legacyRowId)->update(['key_hash' => hash('sha256', $legacyToken->plainText)]);
    DB::table('api_keys')->where('public_id', $taggedRowId)->update(['key_hash' => $taggedToken->keyHash]);
    $now = new DateTimeImmutable('2026-12-01T12:00:00Z');

    foreach ([[$legacyToken, $legacyRowId], [$taggedToken, $taggedRowId]] as [$token, $publicId]) {
        $rows = DB::table('api_keys')->whereIn('key_hash', $codec->lookupDigests($token->plainText))->get();

        expect($rows)->toHaveCount(1)
            ->and($rows[0]->public_id)->toBe($publicId)
            ->and($codec->match($token->plainText, $rows[0]->key_hash, null, null, $now))->toBe(TokenMatchEnum::Current);
    }
});
