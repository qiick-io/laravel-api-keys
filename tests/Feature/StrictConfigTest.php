<?php

declare(strict_types=1);

use Qiick\ApiKeys\ApiKeyAuthenticator;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiter;
use Qiick\ApiKeys\KeyContext;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeKeyAuthorizer;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\TokenCodec;

mutates(ApiKeysServiceProvider::class);

function bootApiKeysProvider(): void
{
    app()->getProvider(ApiKeysServiceProvider::class)->boot();
}

it('fails boot, naming the key and its variable, when a number read from the environment is not a whole number', function (string $key, string $envName, mixed $configured, int $minimum): void {
    config([$key => $configured]);

    expect(bootApiKeysProvider(...))
        ->toThrow(InvalidArgumentException::class, "{$key} ({$envName}) must be a whole number >= {$minimum}.");
})->with([
    'token version typo' => ['api-keys.token_version', 'API_KEYS_TOKEN_VERSION', 'two', 1],
    'token version zero' => ['api-keys.token_version', 'API_KEYS_TOKEN_VERSION', '0', 1],
    'grace typo' => ['api-keys.rotation_grace_hours', 'API_KEYS_ROTATION_GRACE_HOURS', 'sixty', 0],
    'grace ceiling negative' => ['api-keys.rotation_max_grace_hours', 'API_KEYS_ROTATION_MAX_GRACE_HOURS', '-1', 0],
    'usage throttle typo' => ['api-keys.usage_throttle_seconds', 'API_KEYS_USAGE_THROTTLE_SECONDS', 'sixty', 0],
    'default rate limit typo' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 'sixty', 0],
    'default rate limit padded' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', ' 60', 0],
    'notice window typo' => ['api-keys.expiry.notice_days', 'API_KEYS_EXPIRY_NOTICE_DAYS', 'seven', 0],
]);

it('fails boot when the usage switch is not true or false', function (mixed $configured): void {
    config(['api-keys.usage_bypass_throttle_on_ip_change' => $configured]);

    expect(bootApiKeysProvider(...))
        ->toThrow(InvalidArgumentException::class, 'api-keys.usage_bypass_throttle_on_ip_change (API_KEYS_USAGE_BYPASS_ON_IP_CHANGE) must be true or false.');
})->with(['word' => ['off'], 'other digit' => ['2'], 'empty' => [''], 'null' => [null]]);

it('stores the checked numbers and switch back as int and bool', function (): void {
    config([
        'api-keys.token_version' => '1',
        'api-keys.rotation_grace_hours' => '0',
        'api-keys.rotation_max_grace_hours' => '48',
        'api-keys.usage_throttle_seconds' => '30',
        'api-keys.default_rate_limit_per_minute' => '0',
        'api-keys.expiry.notice_days' => '3',
        'api-keys.usage_bypass_throttle_on_ip_change' => '0',
    ]);

    bootApiKeysProvider();

    expect(config('api-keys.token_version'))->toBe(1)
        ->and(config('api-keys.rotation_grace_hours'))->toBe(0)
        ->and(config('api-keys.rotation_max_grace_hours'))->toBe(48)
        ->and(config('api-keys.usage_throttle_seconds'))->toBe(30)
        ->and(config('api-keys.default_rate_limit_per_minute'))->toBe(0)
        ->and(config('api-keys.expiry.notice_days'))->toBe(3)
        ->and(config('api-keys.usage_bypass_throttle_on_ip_change'))->toBeFalse();
});

it('reads a switch set to 1 as true', function (): void {
    config(['api-keys.usage_bypass_throttle_on_ip_change' => '1']);

    bootApiKeysProvider();

    expect(config('api-keys.usage_bypass_throttle_on_ip_change'))->toBeTrue();
});

/**
 * Binds the product seams the authenticator needs and returns a token for the one stored key.
 */
function bindAuthenticatorSeams(FakeApiKeyRepository $repository, ?DateTimeImmutable $lastUsedAt = null): string
{
    config(['api-keys.product_prefix' => 'tst', 'api-keys.environment' => 'test', 'api-keys.failed_attempts_per_minute' => 0, 'cache.default' => 'array']);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(AttemptLimiterContract::class);
    app()->forgetInstance(FailedAttemptLimiter::class);
    app()->forgetInstance(TokenCodec::class);

    $issued = app(TokenCodec::class)->issue();
    $repository->setRecords([new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        tokenVersion: $issued->tokenVersion,
        lastUsedAt: $lastUsedAt,
        lastUsedIp: $lastUsedAt === null ? null : '203.0.113.10',
    )]);
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(KeyAuthorizerContract::class, new FakeKeyAuthorizer);
    app()->instance(ScopeVocabularyContract::class, new ArrayScopeVocabulary(['items:read']));

    return $issued->plainText;
}

it('binds the authenticator with the default rate limit from config', function (): void {
    $token = bindAuthenticatorSeams(new FakeApiKeyRepository);
    config(['api-keys.default_rate_limit_per_minute' => 1]);

    $authenticator = app(ApiKeyAuthenticator::class);
    $authenticator->authenticate($token, new KeyContext('203.0.113.10'));

    expect(fn () => $authenticator->authenticate($token, new KeyContext('203.0.113.10')))
        ->toThrow(fn (ApiKeyRejectionException $rejection) => expect($rejection->errorCode())->toBe('too_many_requests'));
});

it('binds the authenticator with the usage throttle and IP switch from config', function (bool $isBypassedOnIpChange, int $expectedUsages): void {
    $repository = new FakeApiKeyRepository;
    // Used a moment ago from another address: only the IP switch can make this use count.
    $token = bindAuthenticatorSeams($repository, lastUsedAt: new DateTimeImmutable);
    config([
        'api-keys.default_rate_limit_per_minute' => 0,
        'api-keys.usage_throttle_seconds' => 3600,
        'api-keys.usage_bypass_throttle_on_ip_change' => $isBypassedOnIpChange,
    ]);

    app(ApiKeyAuthenticator::class)->authenticate($token, new KeyContext('203.0.113.20'));

    expect($repository->recordedUsages)->toHaveCount($expectedUsages);
})->with(['bypass on' => [true, 1], 'bypass off' => [false, 0]]);
