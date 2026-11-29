<?php

declare(strict_types=1);

use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\TokenCodec;

mutates(ApiKeysServiceProvider::class);

it('binds clock, environment, random source and token codec', function (): void {
    expect(app(ClockContract::class))->toBeInstanceOf(ClockContract::class)
        ->and(app(EnvironmentResolverContract::class)->environment())->toBe(TokenEnvironmentEnum::Test)
        ->and(app(RandomSourceContract::class))->toBeInstanceOf(RandomSourceContract::class);

    $codec = app(TokenCodec::class);
    $token = $codec->issue();

    expect($token->keyPrefix)->toStartWith('tst_test_');
});

it('fails boot of the codec when legacy matchers lack accept_until', function (): void {
    config([
        'api-keys.legacy_matchers' => [stdClass::class],
        'api-keys.legacy.accept_until' => null,
    ]);

    app()->forgetInstance(TokenCodec::class);

    expect(fn () => app(TokenCodec::class))->toThrow(RuntimeException::class);
});
