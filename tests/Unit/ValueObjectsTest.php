<?php

declare(strict_types=1);

use Qiick\ApiKeys\ConfigLifetimePolicy;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\GeneratedTokenData;
use Qiick\ApiKeys\ParsedTokenData;
use Qiick\ApiKeys\RandomBytesService;
use Qiick\ApiKeys\RateLimitDecisionData;
use Qiick\ApiKeys\RotationData;
use Qiick\ApiKeys\TokenCodecService;

mutates(GeneratedTokenData::class);
mutates(ParsedTokenData::class);
mutates(RotationData::class);
mutates(RateLimitDecisionData::class);
mutates(RandomBytesService::class);
mutates(ConfigLifetimePolicy::class);

it('issues the default token version unless told otherwise', function (): void {
    expect((new GeneratedTokenData('plain', 'prefix', 'hash'))->tokenVersion)->toBe(TokenCodecService::DEFAULT_TOKEN_VERSION);
});

it('shows a parsed token without its secret', function (): void {
    $parsed = new ParsedTokenData('tst', TokenEnvironmentEnum::Live, 'ABCDEFGH', 'the-secret', 'tst_live_ABCDEFGH');

    expect($parsed->__debugInfo())->toBe([
        'productPrefix' => 'tst',
        'environment' => 'live',
        'publicId' => 'ABCDEFGH',
        'secret' => '[REDACTED]',
        'keyPrefix' => 'tst_live_ABCDEFGH',
    ]);
});

it('shows a rotation without its secrets, with or without a grace window', function (): void {
    $rotatedAt = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $withGrace = new RotationData('new-plain', 'tst_live_NEWPREFX', 'new-hash', 'old-hash', $rotatedAt->modify('+1 day'), $rotatedAt, 2, 'ek_OLDPREFIX');
    $withoutGrace = new RotationData('new-plain', 'tst_live_NEWPREFX', 'new-hash', null, null, $rotatedAt);

    expect($withGrace->__debugInfo())->toBe([
        'newKeyPrefix' => 'tst_live_NEWPREFX',
        'newKeyHash' => '[REDACTED]',
        'previousKeyHash' => '[REDACTED]',
        'previousKeyValidUntil' => '2026-01-16T12:00:00+00:00',
        'previousKeyPrefix' => 'ek_OLDPREFIX',
        'lastRotatedAt' => '2026-01-15T12:00:00+00:00',
        'tokenVersion' => 2,
        'hashAlgorithm' => 'sha256',
        'newPlainText' => '[REDACTED]',
    ])
        ->and($withGrace->jsonSerialize())->toBe($withGrace->__debugInfo())
        ->and($withoutGrace->__debugInfo())->toMatchArray([
            'previousKeyHash' => null,
            'previousKeyValidUntil' => null,
            'previousKeyPrefix' => null,
            'tokenVersion' => TokenCodecService::DEFAULT_TOKEN_VERSION,
        ])
        ->and($withoutGrace->shouldResetExpiryNotice)->toBeFalse();
});

it('keeps a 60-second window by default and accepts a one-second window', function (): void {
    expect((new RateLimitDecisionData('bucket', 5))->decaySeconds)->toBe(60)
        ->and((new RateLimitDecisionData('bucket', 5, 1))->decaySeconds)->toBe(1);
});

it('rejects a non-positive authorizer quota decision', function (int $maxAttempts): void {
    expect(fn () => new RateLimitDecisionData('bucket', $maxAttempts))
        ->toThrow(InvalidArgumentException::class, 'RateLimitDecisionData maxAttempts must be null or at least 1.');
})->with([0, -1]);

it('draws the requested number of random bytes, at least one', function (): void {
    $source = new RandomBytesService;

    expect(strlen($source->bytes(1)))->toBe(1)
        ->and(strlen($source->bytes(32)))->toBe(32)
        ->and(fn () => $source->bytes(0))->toThrow(InvalidArgumentException::class, 'Random byte length must be at least 1.');
});

it('allows any expiry when a directly constructed lifetime policy is unset or non-positive', function (?int $maxLifetimeDays): void {
    $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $policy = new ConfigLifetimePolicy($maxLifetimeDays);

    expect($policy->allowsExpiry(null, $now))->toBeTrue()
        ->and($policy->allowsExpiry($now->modify('+10 years'), $now))->toBeTrue();
})->with(['unset' => [null], 'zero' => [0], 'negative' => [-5]]);

it('requires an expiry within the window when the lifetime policy is on', function (): void {
    $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $policy = new ConfigLifetimePolicy(1);

    expect($policy->allowsExpiry(null, $now))->toBeFalse()
        ->and($policy->allowsExpiry($now->modify('+1 day'), $now))->toBeTrue()
        ->and($policy->allowsExpiry($now->modify('+1 day +1 second'), $now))->toBeFalse();
});
