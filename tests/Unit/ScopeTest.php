<?php

declare(strict_types=1);

use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;

mutates(ScopeData::class);
mutates(ScopeSetData::class);

function vocabulary(array $scopes = ['users:read', 'users:write', 'keys:read', 'keys:write']): ArrayScopeVocabulary
{
    return new ArrayScopeVocabulary($scopes);
}

it('parses well-formed scope atoms and rejects whitespace, case and junk (A5b)', function (): void {
    expect(ScopeData::tryFromString('users:read'))->toEqual(new ScopeData('users', 'read'))
        ->and(ScopeData::tryFromString('users:write')?->value())->toBe('users:write')
        ->and(ScopeData::tryFromString(' users:read '))->toBeNull()
        ->and(ScopeData::tryFromString('Users:Read'))->toBeNull()
        ->and(ScopeData::tryFromString('users:READ'))->toBeNull()
        ->and(ScopeData::tryFromString("users:read\n"))->toBeNull()
        ->and(ScopeData::tryFromString('users:admin'))->toBeNull()
        ->and(ScopeData::tryFromString('items:delete'))->toBeNull()
        ->and(ScopeData::tryFromString('tools:call'))->toBeNull()
        ->and(ScopeData::tryFromString('api_keys:read'))->toBeNull()
        ->and(ScopeData::tryFromString('org.items:read'))->toBeNull()
        ->and(ScopeData::tryFromString(''))->toBeNull();
});

it('invalidates the entire stored scope set when one scope leaves the vocabulary', function (): void {
    $stored = ['items:read', 'reports:read'];

    expect(ScopeSetData::parseStored($stored, vocabulary($stored))->values())->toBe($stored)
        ->and(ScopeSetData::parseStored($stored, vocabulary(['items:read']))->values())->toBe([]);
});

it('rejects crafted constructor atoms that would inject into WWW-Authenticate', function (): void {
    expect(fn () => new ScopeData('users', 'read", scope="evil'))
        ->toThrow(InvalidArgumentException::class);
});

it('lets write satisfy read on the same resource only (A5)', function (): void {
    $read = ScopeData::tryFromString('users:read');
    $write = ScopeData::tryFromString('users:write');
    $keysRead = ScopeData::tryFromString('keys:read');

    expect($write->satisfies($read))->toBeTrue()
        ->and($read->satisfies($write))->toBeFalse()
        ->and($read->satisfies($read))->toBeTrue()
        ->and($write->satisfies($write))->toBeTrue()
        ->and($write->satisfies($keysRead))->toBeFalse()
        ->and($keysRead->satisfies($read))->toBeFalse();
});

it('fail-closes parseStored on empty, non-list, unknown, whitespace, case and duplicates (A5, A5b)', function (): void {
    $vocab = vocabulary();

    expect(ScopeSetData::parseStored(null, $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored([], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['users:read' => true], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['users:read', 1], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['users:read', 'unknown:read'], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored([' users:read '], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['Users:Read'], $vocab)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['users:read', 'users:read'], $vocab)->isEmpty())->toBeTrue();
});

it('fail-closes when a malformed element is still claimed by the vocabulary', function (): void {
    // Ensures the tryFromString null branch returns empty even if contains() is true.
    $acceptAll = new class implements ScopeVocabularyContract
    {
        public function all(): array
        {
            return [];
        }

        public function contains(string $value): bool
        {
            return true;
        }
    };

    expect(ScopeSetData::parseStored([' users:read '], $acceptAll)->isEmpty())->toBeTrue()
        ->and(ScopeSetData::parseStored(['Users:Read'], $acceptAll)->isEmpty())->toBeTrue();
});

it('keeps highest-per-resource after a successful parse (A5)', function (): void {
    $set = ScopeSetData::parseStored(['users:read', 'users:write', 'keys:read'], vocabulary());

    expect($set->isEmpty())->toBeFalse()
        ->and($set->values())->toBe(['users:write', 'keys:read'])
        ->and($set->allows(ScopeData::tryFromString('users:read')))->toBeTrue()
        ->and($set->allows(ScopeData::tryFromString('users:write')))->toBeTrue()
        ->and($set->allows(ScopeData::tryFromString('keys:read')))->toBeTrue()
        ->and($set->allows(ScopeData::tryFromString('keys:write')))->toBeFalse();
});

it('does not allow anything from an empty set', function (): void {
    $set = new ScopeSetData([]);

    expect($set->isEmpty())->toBeTrue()
        ->and($set->values())->toBe([])
        ->and($set->allows(ScopeData::tryFromString('users:read')))->toBeFalse();
});

it('offers implied reads to the authorizer and demotes write when ceiling is read-only', function (): void {
    $expanded = ScopeSetData::parseStoredExpanded(['users:write', 'keys:read'], vocabulary());

    expect($expanded->values())->toBe(['users:write', 'keys:read'])
        ->and($expanded->valuesOfferedToAuthorizer())->toBe(['users:write', 'keys:read', 'users:read']);

    // Read-before-write: ContinueToBreak must not stop the loop before the write.
    $readFirst = ScopeSetData::parseStoredExpanded(['keys:read', 'users:write'], vocabulary());
    expect($readFirst->valuesOfferedToAuthorizer())->toBe(['keys:read', 'users:write', 'users:read']);

    $narrowed = $expanded->narrowedTo(['users:read', 'keys:read'])->collapsed();

    expect($narrowed->values())->toBe(['users:read', 'keys:read'])
        ->and($narrowed->allows(ScopeData::tryFromString('users:read')))->toBeTrue()
        ->and($narrowed->allows(ScopeData::tryFromString('users:write')))->toBeFalse();
});

it('keeps write when the ceiling still allows write', function (): void {
    $expanded = ScopeSetData::parseStoredExpanded(['users:write'], vocabulary());
    $narrowed = $expanded->narrowedTo(['users:write', 'users:read'])->collapsed();

    expect($narrowed->values())->toBe(['users:write'])
        ->and($narrowed->allows(ScopeData::tryFromString('users:read')))->toBeTrue();
});

it('dedupes granted scopes when write demotes onto an already-kept read', function (): void {
    $expanded = ScopeSetData::parseStoredExpanded(['users:read', 'users:write'], vocabulary());
    $narrowed = $expanded->narrowedTo(['users:read']);

    expect($narrowed->values())->toBe(['users:read'])
        ->and($narrowed->collapsed()->values())->toBe(['users:read']);
});

it('names the expected pattern when a scope atom is invalid', function (): void {
    try {
        new ScopeData('Items', 'read');
        $this->fail('expected an invalid scope atom');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('Scope atom must match '.ScopeData::PATTERN);
    }
});
