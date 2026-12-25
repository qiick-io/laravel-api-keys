<?php

declare(strict_types=1);

use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\LegacyTokenMatcherContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeKeyAuthorizer;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\TokenCodecService;

mutates(ApiKeysServiceProvider::class);

function bootApiKeysProvider(): void
{
    app()->getProvider(ApiKeysServiceProvider::class)->boot();
}

it('rejects invalid matcher, recipient and lifetime configuration at boot', function (string $key, mixed $value): void {
    config(['api-keys.legacy.accept_until' => '2027-01-15T00:00:00Z', $key => $value]);

    expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, $key);
})->with([
    ['api-keys.legacy_matchers', stdClass::class],
    ['api-keys.legacy_matchers', [42]],
    ['api-keys.legacy_matchers', [new stdClass]],
    ['api-keys.expiry.recipients', ['owners']],
    ['api-keys.max_lifetime_days', PHP_INT_MAX],
]);

it('accepts the maximum key lifetime and reports the supported range for a longer one', function (): void {
    config(['api-keys.max_lifetime_days' => 36_500]);
    bootApiKeysProvider();

    config(['api-keys.max_lifetime_days' => 36_501]);
    expect(bootApiKeysProvider(...))->toThrow(function (InvalidArgumentException $exception): void {
        expect($exception->getMessage())->toBe(
            'api-keys.max_lifetime_days (API_KEYS_MAX_LIFETIME_DAYS) must be a whole number of days between 1 and 36500, or unset to disable.',
        );
    });
});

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
    'notice window typo' => ['api-keys.expiry.notice_days', 'API_KEYS_EXPIRY_NOTICE_DAYS', 'seven', 0],
]);

it('accepts a setting at its maximum and fails boot above it, before any date arithmetic', function (string $key, string $envName, int $maximum): void {
    config(['api-keys.rotation_max_grace_hours' => 8_760, $key => $maximum]);
    bootApiKeysProvider();

    foreach ([$maximum + 1, PHP_INT_MAX] as $tooLarge) {
        config([$key => $tooLarge]);
        expect(bootApiKeysProvider(...))
            ->toThrow(InvalidArgumentException::class, "{$key} ({$envName}) must be at most {$maximum}.");
    }
})->with([
    'notice window' => ['api-keys.expiry.notice_days', 'API_KEYS_EXPIRY_NOTICE_DAYS', 36_500],
    'claim lease' => ['api-keys.expiry.claim_lease_seconds', 'API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS', 86_400],
    'legacy warning window' => ['api-keys.legacy.warn_days_before', 'API_KEYS_LEGACY_WARN_DAYS_BEFORE', 36_500],
    'grace' => ['api-keys.rotation_grace_hours', 'API_KEYS_ROTATION_GRACE_HOURS', 8_760],
    'grace ceiling' => ['api-keys.rotation_max_grace_hours', 'API_KEYS_ROTATION_MAX_GRACE_HOURS', 8_760],
]);

it('fails boot when the rotation grace is above its ceiling, instead of rotating with no grace', function (): void {
    config(['api-keys.rotation_grace_hours' => 168, 'api-keys.rotation_max_grace_hours' => 168]);
    bootApiKeysProvider();

    config(['api-keys.rotation_grace_hours' => '200']);
    expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, 'api-keys.rotation_grace_hours (API_KEYS_ROTATION_GRACE_HOURS) must not exceed api-keys.rotation_max_grace_hours (API_KEYS_ROTATION_MAX_GRACE_HOURS), which is 168.');
});

it('boots with refused values only to replace the config cache that holds them', function (?string $command, bool $isCached, bool $isBooted): void {
    config(['api-keys.rotation_grace_hours' => 200, 'api-keys.rotation_max_grace_hours' => 168]);
    app()->instance('config_loaded_from_cache', $isCached);
    $arguments = $_SERVER['argv'];
    $_SERVER['argv'] = array_values(array_filter(['artisan', '--no-interaction', $command]));

    try {
        $isBooted
            ? expect(bootApiKeysProvider(...))->not->toThrow(InvalidArgumentException::class)
            : expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, 'must not exceed');
    } finally {
        $_SERVER['argv'] = $arguments;
    }
})->with([
    'config:clear' => ['config:clear', true, true],
    'config:cache' => ['config:cache', true, true],
    'optimize:clear' => ['optimize:clear', true, true],
    'optimize' => ['optimize', true, true],
    'the values config:cache would store' => ['config:cache', false, false],
    'any other command' => ['migrate', true, false],
    'no command' => [null, true, false],
]);

it('validates a cached config in a web request, whatever its arguments say', function (): void {
    config(['api-keys.rotation_grace_hours' => 200, 'api-keys.rotation_max_grace_hours' => 168]);
    app()->instance('config_loaded_from_cache', true);
    $arguments = $_SERVER['argv'];
    $_SERVER['argv'] = ['index.php', 'config:clear'];
    $isRunningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $isRunningInConsole->setValue(app(), false);

    try {
        expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, 'must not exceed');
    } finally {
        $_SERVER['argv'] = $arguments;
        $isRunningInConsole->setValue(app(), true);
    }
});

it('fails boot when the usage switch is not true or false', function (mixed $configured): void {
    config(['api-keys.usage_bypass_throttle_on_ip_change' => $configured]);

    expect(bootApiKeysProvider(...))
        ->toThrow(InvalidArgumentException::class, 'api-keys.usage_bypass_throttle_on_ip_change (API_KEYS_USAGE_BYPASS_ON_IP_CHANGE) must be true or false.');
})->with(['word' => ['off'], 'other digit' => ['2'], 'empty' => [''], 'null' => [null]]);

it('rejects rate limits outside their deployment range in config and in the raw environment', function (string $key, string $environmentVariable, int $maximum, mixed $invalidValue, bool $isRaw): void {
    config([$key => $isRaw ? 20 : $invalidValue]);

    if ($isRaw) {
        $_ENV[$environmentVariable] = $_SERVER[$environmentVariable] = $invalidValue;
    }

    try {
        expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, "{$key} ({$environmentVariable}) must be a whole number between 1 and {$maximum}.");
    } finally {
        unset($_ENV[$environmentVariable], $_SERVER[$environmentVariable]);
    }
})->with([
    'failed attempts disabled in cached config' => ['api-keys.failed_attempts_per_minute', 'API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', 600, 0, false],
    'failed attempts above maximum in config' => ['api-keys.failed_attempts_per_minute', 'API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', 600, 601, false],
    'failed attempts disabled in the raw environment' => ['api-keys.failed_attempts_per_minute', 'API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', 600, '0', true],
    'failed attempts above maximum in the raw environment' => ['api-keys.failed_attempts_per_minute', 'API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', 600, '601', true],
    'default quota disabled in cached config' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, 0, false],
    'default quota typo' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, 'sixty', false],
    'default quota padded' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, ' 60', false],
    'default quota above maximum in config' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, 6001, false],
    'default quota disabled in the raw environment' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, '0', true],
    'default quota above maximum in the raw environment' => ['api-keys.default_rate_limit_per_minute', 'API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE', 6000, '6001', true],
]);

it('stores the checked numbers and switch back as int and bool', function (): void {
    config([
        'api-keys.token_version' => '1',
        'api-keys.rotation_grace_hours' => '0',
        'api-keys.rotation_max_grace_hours' => '48',
        'api-keys.usage_throttle_seconds' => '30',
        'api-keys.failed_attempts_per_minute' => '600',
        'api-keys.default_rate_limit_per_minute' => '6000',
        'api-keys.expiry.notice_days' => '3',
        'api-keys.usage_bypass_throttle_on_ip_change' => '0',
    ]);

    bootApiKeysProvider();

    expect(config('api-keys.token_version'))->toBe(1)
        ->and(config('api-keys.rotation_grace_hours'))->toBe(0)
        ->and(config('api-keys.rotation_max_grace_hours'))->toBe(48)
        ->and(config('api-keys.usage_throttle_seconds'))->toBe(30)
        ->and(config('api-keys.failed_attempts_per_minute'))->toBe(600)
        ->and(config('api-keys.default_rate_limit_per_minute'))->toBe(6000)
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
    config(['api-keys.product_prefix' => 'tst', 'api-keys.environment' => 'test', 'cache.default' => 'array']);
    app()->forgetInstance('cache.store');
    app()->forgetInstance(AttemptLimiterContract::class);
    app()->forgetInstance(FailedAttemptLimiterService::class);
    app()->forgetInstance(TokenCodecService::class);

    $issued = app(TokenCodecService::class)->issue();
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

    $authenticator = app(ApiKeyAuthenticationService::class);
    $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    expect(fn () => $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false)))
        ->toThrow(fn (ApiKeyRejectionException $rejection) => expect($rejection->errorCode())->toBe('too_many_requests'));
});

it('tunes usage writes on IP change independently of the key quota', function (bool $isBypassedOnIpChange, int $expectedUsages): void {
    $repository = new FakeApiKeyRepository;
    // Used a moment ago from another address: only the IP switch can make this use count.
    $token = bindAuthenticatorSeams($repository, lastUsedAt: new DateTimeImmutable);
    config([
        'api-keys.default_rate_limit_per_minute' => 1,
        'api-keys.usage_throttle_seconds' => 3600,
        'api-keys.usage_bypass_throttle_on_ip_change' => $isBypassedOnIpChange,
    ]);

    $authenticator = app(ApiKeyAuthenticationService::class);
    $authenticator->authenticate($token, new KeyContextData('203.0.113.20', isPerimeterRequired: false));
    expect(fn () => $authenticator->authenticate($token, new KeyContextData('203.0.113.30', isPerimeterRequired: false)))
        ->toThrow(fn (ApiKeyRejectionException $rejection) => expect($rejection->errorCode())->toBe('too_many_requests'));

    expect($repository->recordedUsages)->toHaveCount($expectedUsages);
})->with(['bypass on' => [true, 1], 'bypass off' => [false, 0]]);

it('fails boot on a number past PHP_INT_MAX and on a token version the codec cannot issue', function (string $key, mixed $configured, string $message): void {
    config([$key => $configured]);

    expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'overflowing throttle' => ['api-keys.usage_throttle_seconds', '99999999999999999999', 'api-keys.usage_throttle_seconds (API_KEYS_USAGE_THROTTLE_SECONDS) must be a whole number >= 0.'],
    'token version three' => ['api-keys.token_version', '3', 'api-keys.token_version must be 1 or 2.'],
]);

it('reads the raw variable too, so a config published with casts cannot turn a typo into 0', function (string $envName, string $key, mixed $castValue, string $message): void {
    $_ENV[$envName] = $_SERVER[$envName] = 'sixty';
    config([$key => $castValue]);

    try {
        expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, $message);
    } finally {
        unset($_ENV[$envName], $_SERVER[$envName]);
    }
})->with([
    'number' => ['API_KEYS_USAGE_THROTTLE_SECONDS', 'api-keys.usage_throttle_seconds', 0, 'api-keys.usage_throttle_seconds (API_KEYS_USAGE_THROTTLE_SECONDS) must be a whole number >= 0.'],
    'switch' => ['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE', 'api-keys.usage_bypass_throttle_on_ip_change', true, 'api-keys.usage_bypass_throttle_on_ip_change (API_KEYS_USAGE_BYPASS_ON_IP_CHANGE) must be true or false.'],
]);

it('accepts the variable spellings env() itself reads as booleans', function (string $raw): void {
    $_ENV['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'] = $_SERVER['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'] = $raw;
    config(['api-keys.usage_bypass_throttle_on_ip_change' => true]);

    try {
        bootApiKeysProvider();

        expect(config('api-keys.usage_bypass_throttle_on_ip_change'))->toBeTrue();
    } finally {
        unset($_ENV['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'], $_SERVER['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE']);
    }
})->with(['true', 'TRUE', '(true)', '1']);

it('autowires the authenticator, so contextual bindings and makeWith overrides apply', function (): void {
    $token = bindAuthenticatorSeams(new FakeApiKeyRepository);
    app()->when(ApiKeyAuthenticationService::class)->needs(KeyAuthorizerContract::class)
        ->give(fn () => new FakeKeyAuthorizer(actor: new AuthorizationDecisionData(false, 'Refused by the contextual authorizer.')));

    expect(fn () => app(ApiKeyAuthenticationService::class)->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false)))
        ->toThrow(ApiKeyRejectionException::class, 'Refused by the contextual authorizer.');

    app()->when(ApiKeyAuthenticationService::class)->needs(KeyAuthorizerContract::class)->give(fn () => new FakeKeyAuthorizer);
    $authenticator = app()->makeWith(ApiKeyAuthenticationService::class, ['defaultRateLimitPerMinute' => 1]);
    $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    expect(fn () => $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false)))
        ->toThrow(fn (ApiKeyRejectionException $rejection) => expect($rejection->errorCode())->toBe('too_many_requests'));
});

it('drops refusal overrides when Laravel resets the scope, and falls back to config', function (): void {
    config(['api-keys.resource_metadata_url' => 'https://api.example.com/.well-known/oauth-protected-resource']);
    ApiKeyRejectionException::setResourceMetadataUrl('https://other.example.com/.well-known/oauth-protected-resource');
    ApiKeyRejectionException::setTranslator(static fn (string $key, array $replace): string => 'translated');

    // What the queue worker and Octane do between jobs and requests.
    app()->forgetScopedInstances();

    $response = ApiKeyRejectionException::invalidToken()->render();

    expect($response->headers->get('WWW-Authenticate'))
        ->toBe('Bearer error="invalid_token", resource_metadata="https://api.example.com/.well-known/oauth-protected-resource"')
        ->and($response->getData(true)['message'])->toBe('The API key is not valid.');
});

it('rejects invalid raw quota values even when published config supplies a valid fallback', function (string $raw): void {
    $_ENV['API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE'] = $_SERVER['API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE'] = $raw;
    config(['api-keys.default_rate_limit_per_minute' => 60]);

    try {
        expect(bootApiKeysProvider(...))
            ->toThrow(InvalidArgumentException::class, 'api-keys.default_rate_limit_per_minute (API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE) must be a whole number between 1 and 6000.');
    } finally {
        unset($_ENV['API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE'], $_SERVER['API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE']);
    }
})->with(['false', 'null', '(null)', 'empty', '']);

it('keeps a limit the product gave the authenticator before the package registered', function (): void {
    $token = bindAuthenticatorSeams(new FakeApiKeyRepository);
    config(['api-keys.default_rate_limit_per_minute' => 60]);

    // A fresh application with the product's contextual value in place before the provider registers.
    app()->when(ApiKeyAuthenticationService::class)->needs('$defaultRateLimitPerMinute')->give(1);
    app()->register(ApiKeysServiceProvider::class, force: true);

    $authenticator = app(ApiKeyAuthenticationService::class);
    $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    expect(fn () => $authenticator->authenticate($token, new KeyContextData('203.0.113.10', isPerimeterRequired: false)))
        ->toThrow(fn (ApiKeyRejectionException $rejection) => expect($rejection->errorCode())->toBe('too_many_requests'));
});

it('clears a configured resource metadata URL and a bound translator when set to null', function (): void {
    config(['api-keys.resource_metadata_url' => 'https://api.example.com/.well-known/oauth-protected-resource']);
    app()->scoped(ApiKeyRejectionException::TRANSLATOR_BINDING, fn () => static fn (string $key, array $replace): string => 'translated');

    ApiKeyRejectionException::setResourceMetadataUrl(null);
    ApiKeyRejectionException::setTranslator(null);
    $response = ApiKeyRejectionException::invalidToken()->render();

    expect($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"')
        ->and($response->getData(true)['message'])->toBe('The API key is not valid.');
});

it('lists every nested key that older published configs can miss', function (): void {
    expect(array_keys(ApiKeysServiceProvider::nestedDefaults()))->toBe([
        'expiry.notice_days',
        'expiry.claim_lease_seconds',
        'expiry.recipients',
        'expiry.notification',
        'quotas.schedule',
        'legacy.accept_until',
        'legacy.warn_days_before',
        'legacy.warning_notification',
    ]);
});

it('reads a switch as a boolean or as the digit an environment variable gives', function (mixed $configured, bool $expected): void {
    config(['api-keys.usage_bypass_throttle_on_ip_change' => $configured]);

    expect(app()->getProvider(ApiKeysServiceProvider::class)->booleanSetting('api-keys.usage_bypass_throttle_on_ip_change'))->toBe($expected);
})->with([[true, true], [1, true], ['1', true], [false, false], [0, false], ['0', false]]);

it('refuses a number that is not written as a whole number', function (mixed $configured): void {
    config(['api-keys.usage_throttle_seconds' => $configured]);

    expect(fn () => app()->getProvider(ApiKeysServiceProvider::class)->wholeNumberSetting('api-keys.usage_throttle_seconds', -10))
        ->toThrow(InvalidArgumentException::class, 'api-keys.usage_throttle_seconds must be a whole number >= -10.');
})->with(['null' => [null], 'float' => [1.5], 'boolean' => [true], 'signed string' => ['-5'], 'leading zero' => ['007']]);

it('accepts every documented spelling of a switch in the raw environment', function (string $raw): void {
    $_ENV['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'] = $_SERVER['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'] = $raw;

    try {
        expect(bootApiKeysProvider(...))->not->toThrow(InvalidArgumentException::class);
    } finally {
        unset($_ENV['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE'], $_SERVER['API_KEYS_USAGE_BYPASS_ON_IP_CHANGE']);
    }
})->with(['true', 'false', '(true)', '(false)', '1', '0', 'FALSE']);

it('gives the authenticator the configured usage throttle, zero included', function (int $seconds): void {
    config(['api-keys.usage_throttle_seconds' => $seconds]);
    app()->instance(ApiKeyRepositoryContract::class, new FakeApiKeyRepository);
    app()->instance(ScopeVocabularyContract::class, new ArrayScopeVocabulary(['projects:read']));
    app()->instance(KeyAuthorizerContract::class, new FakeKeyAuthorizer);

    $authenticator = app(ApiKeyAuthenticationService::class);

    expect((new ReflectionProperty($authenticator, 'usageThrottleSeconds'))->getValue($authenticator))->toBe($seconds);
})->with([0, 17]);

it('accepts a rotation without any grace', function (): void {
    config(['api-keys.rotation_grace_hours' => 0, 'api-keys.rotation_max_grace_hours' => 0]);

    expect(bootApiKeysProvider(...))->not->toThrow(InvalidArgumentException::class);
});

it('checks every legacy matcher, also one behind a valid instance', function (): void {
    config([
        'api-keys.legacy.accept_until' => '2027-01-15T00:00:00Z',
        'api-keys.legacy_matchers' => [Mockery::mock(LegacyTokenMatcherContract::class), stdClass::class],
    ]);

    expect(bootApiKeysProvider(...))->toThrow(InvalidArgumentException::class, 'api-keys.legacy_matchers entries must resolve');
});

it('accepts a matcher bound under a container name and refuses one that resolves to something else', function (): void {
    config(['api-keys.legacy.accept_until' => '2027-01-15T00:00:00Z', 'api-keys.legacy_matchers' => ['app.legacy-matcher']]);
    app()->bind('app.legacy-matcher', fn () => Mockery::mock(LegacyTokenMatcherContract::class));
    bootApiKeysProvider();
    app()->forgetInstance(TokenCodecService::class);

    expect(app(TokenCodecService::class))->toBeInstanceOf(TokenCodecService::class);

    app()->bind('app.legacy-matcher', fn () => new stdClass);
    app()->forgetInstance(TokenCodecService::class);

    expect(fn () => app(TokenCodecService::class))->toThrow(InvalidArgumentException::class, 'api-keys.legacy_matchers entries must resolve');
});
