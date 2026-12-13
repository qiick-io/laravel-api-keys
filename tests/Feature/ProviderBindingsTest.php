<?php

declare(strict_types=1);

use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\Tests\Support\RegexLegacyTokenMatcher;
use Qiick\ApiKeys\TokenCodecService;

mutates(ApiKeysServiceProvider::class);

function freshBinding(string $abstract): mixed
{
    app()->forgetInstance($abstract);

    return app($abstract);
}

it('picks the token environment from config, else from the app environment', function (mixed $configured, string $appEnvironment, TokenEnvironmentEnum $expected): void {
    config(['api-keys.environment' => $configured]);
    app()->detectEnvironment(fn () => $appEnvironment);

    expect(freshBinding(EnvironmentResolverContract::class)->environment())->toBe($expected);
})->with([
    'configured live' => ['live', 'local', TokenEnvironmentEnum::Live],
    'configured test' => ['test', 'production', TokenEnvironmentEnum::Test],
    'unset, production' => [null, 'production', TokenEnvironmentEnum::Live],
    'empty, production' => ['', 'production', TokenEnvironmentEnum::Live],
    'unset, local' => [null, 'local', TokenEnvironmentEnum::Test],
    'not a string, local' => [1, 'local', TokenEnvironmentEnum::Test],
]);

it('refuses a token environment other than live or test', function (): void {
    config(['api-keys.environment' => 'staging']);

    expect(fn () => freshBinding(EnvironmentResolverContract::class))
        ->toThrow(InvalidArgumentException::class, 'api-keys.environment must be "live" or "test" when set.');
});

it('refuses to build the codec without a product prefix', function (mixed $productPrefix): void {
    config(['api-keys.product_prefix' => $productPrefix]);

    expect(fn () => freshBinding(TokenCodecService::class))
        ->toThrow(InvalidArgumentException::class, 'api-keys.product_prefix must be set to a three-letter product code before issuing tokens.');
})->with(['unset' => [null], 'empty' => [''], 'not a string' => [123]]);

it('issues the configured token version, 1 or 2 only', function (int $tokenVersion): void {
    config(['api-keys.token_version' => $tokenVersion]);

    expect(freshBinding(TokenCodecService::class)->issue()->tokenVersion)->toBe($tokenVersion);
})->with([1, 2]);

it('refuses any other token version', function (mixed $tokenVersion): void {
    config(['api-keys.token_version' => $tokenVersion]);

    expect(fn () => freshBinding(TokenCodecService::class))
        ->toThrow(InvalidArgumentException::class, 'api-keys.token_version must be 1 or 2.');
})->with(['zero' => [0], 'three' => [3], 'string' => ['2']]);

it('issues the configured digest algorithm', function (): void {
    config(['api-keys.hash_algorithm' => 'sha512']);
    $token = freshBinding(TokenCodecService::class)->issue();

    expect($token->hashAlgorithm)->toBe('sha512')->and($token->keyHash)->toStartWith('$sha512$v=1$');
});

it('rejects unknown or malformed issuance algorithms at boot and resolution', function (mixed $algorithm): void {
    config(['api-keys.hash_algorithm' => $algorithm]);
    $provider = app()->getProvider(ApiKeysServiceProvider::class);

    expect(fn () => $provider->boot())->toThrow(InvalidArgumentException::class, 'api-keys.hash_algorithm')
        ->and(fn () => freshBinding(TokenCodecService::class))->toThrow(InvalidArgumentException::class, 'api-keys.hash_algorithm');
})->with(['SHA512', 'md5', null, 512]);

it('takes legacy matchers as class names or instances, skipping anything else', function (): void {
    $cutOff = new DateTimeImmutable('2099-01-01T00:00:00Z');
    $otherMatcher = new RegexLegacyTokenMatcher('/^(?<prefix>zz_[A-Za-z0-9]{9})[A-Za-z0-9]{31}$/D', $cutOff);
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle($cutOff));
    config([
        'api-keys.legacy.accept_until' => '2099-01-01T00:00:00Z',
        // Junk first: a matcher list must skip it, never stop at it or keep it.
        'api-keys.legacy_matchers' => [new stdClass, 42, RegexLegacyTokenMatcher::class, $otherMatcher],
    ]);

    $codec = freshBinding(TokenCodecService::class);
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');

    expect($codec->prefixOf('ek_ABCDEFGHI'.str_repeat('a', 31), $now))->toBe('ek_ABCDEFGHI')
        ->and($codec->prefixOf('zz_ABCDEFGHI'.str_repeat('a', 31), $now))->toBe('zz_ABCDEFGHI');
});

it('stops accepting legacy tokens at the configured cut-off, even when a matcher would go on', function (): void {
    app()->bind(RegexLegacyTokenMatcher::class, fn () => RegexLegacyTokenMatcher::externaEkStyle(new DateTimeImmutable('2099-01-01T00:00:00Z')));
    config([
        'api-keys.legacy.accept_until' => '2027-01-01T00:00:00Z',
        'api-keys.legacy_matchers' => [RegexLegacyTokenMatcher::class],
    ]);

    $codec = freshBinding(TokenCodecService::class);
    $legacyToken = 'ek_ABCDEFGHI'.str_repeat('a', 31);

    expect($codec->prefixOf($legacyToken, new DateTimeImmutable('2026-12-31T23:59:59Z')))->toBe('ek_ABCDEFGHI')
        ->and($codec->prefixOf($legacyToken, new DateTimeImmutable('2027-01-01T00:00:00Z')))->toBeNull();
});

it('refuses a legacy matcher class that is not a LegacyTokenMatcherContract', function (): void {
    config([
        'api-keys.legacy.accept_until' => '2099-01-01T00:00:00Z',
        'api-keys.legacy_matchers' => [stdClass::class],
    ]);

    expect(fn () => freshBinding(TokenCodecService::class))
        ->toThrow(InvalidArgumentException::class, 'api-keys.legacy_matchers entries must resolve to LegacyTokenMatcherContract instances.');
});

it('reads a legacy matcher list that is not an array as empty', function (): void {
    config(['api-keys.legacy_matchers' => 'not-a-list', 'api-keys.legacy.accept_until' => null]);

    expect(freshBinding(TokenCodecService::class)->prefixOf('ek_ABCDEFGHI'.str_repeat('a', 31), new DateTimeImmutable))->toBeNull();
});
