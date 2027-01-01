<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\CacheAttemptLimiterService;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\UsageSideEffectContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\Http\BearerTokenService;
use Qiick\ApiKeys\Http\KeyContextService;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\RateLimitDecisionData;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;
use Qiick\ApiKeys\Testing\DummyMatchProbe;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeAttemptLimiter;
use Qiick\ApiKeys\Testing\FakeKeyAuthorizer;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Testing\FixedEnvironment;
use Qiick\ApiKeys\Testing\FixedRandomSource;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\Tests\Support\RegexLegacyTokenMatcher;
use Qiick\ApiKeys\Tests\Support\UnavailableAttemptLimiter;
use Qiick\ApiKeys\TokenCodecService;

mutates(ApiKeyAuthenticationService::class);
mutates(AuthorizationDecisionData::class);

function makeCodec(?DummyMatchProbe $probe = null): TokenCodecService
{
    return new TokenCodecService(
        productPrefix: 'tst',
        environment: new FixedEnvironment(TokenEnvironmentEnum::Test),
        random: new FixedRandomSource('fixed-seed-for-deterministic-api-key-tests!!'),
        onDummyMatch: $probe !== null ? $probe->record(...) : null,
    );
}

/**
 * @param  array{
 *     repository?: FakeApiKeyRepository,
 *     authorizer?: KeyAuthorizerContract,
 *     limiter?: AttemptLimiterContract,
 *     failedLimiter?: FailedAttemptLimiterService|null,
 *     clock?: FixedClock,
 *     throttle?: int,
 *     bypassIp?: bool,
 *     defaultRate?: int,
 *     record?: InMemoryApiKeyRecord,
 *     token?: string,
 *     exceptionReporter?: callable(Throwable): void,
 *     usageSideEffect?: UsageSideEffectContract,
 *     probe?: DummyMatchProbe,
 * }  $overrides
 * @return array{
 *     auth: ApiKeyAuthenticationService,
 *     codec: TokenCodecService,
 *     token: string,
 *     prefix: string,
 *     hash: string,
 *     record: InMemoryApiKeyRecord,
 *     repository: FakeApiKeyRepository,
 *     authorizer: KeyAuthorizerContract,
 *     limiter: FakeAttemptLimiter,
 *     clock: FixedClock,
 *     now: DateTimeImmutable,
 *     probe: DummyMatchProbe|null,
 * }
 */
function authenticator(array $overrides = []): array
{
    $probe = $overrides['probe'] ?? null;
    $codec = makeCodec($probe);
    $issued = $codec->issue();
    $now = new DateTimeImmutable('2026-01-15 12:00:00');

    $record = $overrides['record'] ?? new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read', 'items:write'],
    );

    $repository = $overrides['repository'] ?? new FakeApiKeyRepository([$record]);
    $authorizer = $overrides['authorizer'] ?? new FakeKeyAuthorizer;
    $limiter = $overrides['limiter'] ?? new FakeAttemptLimiter;
    $clock = $overrides['clock'] ?? new FixedClock($now);

    // Omit throttle / bypass / defaultRate unless overridden so constructor
    // defaults stay load-bearing for mutation coverage.
    $params = [
        'codec' => $codec,
        'repository' => $repository,
        'authorizer' => $authorizer,
        'vocabulary' => new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        'ipAllowlist' => new IpAllowlistService,
        'usageRecorder' => new ApiKeyUsageService,
        'clock' => $clock,
        'attemptLimiter' => $limiter,
        'failedAttemptLimiter' => $overrides['failedLimiter'] ?? null,
        'exceptionReporter' => $overrides['exceptionReporter'] ?? null,
        'usageSideEffect' => $overrides['usageSideEffect'] ?? null,
    ];

    if (array_key_exists('throttle', $overrides)) {
        $params['usageThrottleSeconds'] = $overrides['throttle'];
    }

    if (array_key_exists('bypassIp', $overrides)) {
        $params['bypassThrottleOnIpChange'] = $overrides['bypassIp'];
    }

    if (array_key_exists('defaultRate', $overrides)) {
        $params['defaultRateLimitPerMinute'] = $overrides['defaultRate'];
    }

    $auth = new ApiKeyAuthenticationService(...$params);

    return [
        'auth' => $auth,
        'codec' => $codec,
        'token' => $overrides['token'] ?? $issued->plainText,
        'prefix' => $issued->keyPrefix,
        'hash' => $issued->keyHash,
        'record' => $record,
        'repository' => $repository,
        'authorizer' => $authorizer,
        'limiter' => $limiter,
        'clock' => $clock,
        'now' => $now,
        'probe' => $probe,
    ];
}

function keyContext(?string $ip = '203.0.113.10'): KeyContextData
{
    return new KeyContextData(ip: $ip, isPerimeterRequired: false);
}

it('passes a bounded UTF-8 user agent and UTC timestamp to the usage adapter', function (string $userAgent, ?string $expected): void {
    config(['app.timezone' => 'Europe/Berlin']);
    $clock = new FixedClock(new DateTimeImmutable('2026-03-29T04:30:00+02:00'));
    ['auth' => $auth, 'token' => $token, 'repository' => $repository] = authenticator(['clock' => $clock]);

    $auth->authenticate($token, new KeyContextData(ip: '203.0.113.10', userAgent: $userAgent, isPerimeterRequired: false));

    expect($repository->recordedUsages[0]['userAgent'])->toBe($expected)
        ->and($repository->recordedUsages[0]['usedAt']->format(DateTimeInterface::ATOM))->toBe('2026-03-29T02:30:00+00:00');
})->with([
    'short ASCII' => ['Example client', 'Example client'],
    'long ASCII' => [str_repeat('A', 5000), str_repeat('A', 512)],
    'multibyte' => [str_repeat('é', 513), str_repeat('é', 512)],
    'invalid UTF-8' => ["agent\xFF", null],
    'NUL' => ["agent\0", null],
]);

it('refuses non-positive stored quotas in any window', function (string $setter, int $quota): void {
    ['record' => $record] = authenticator();
    ['auth' => $auth, 'token' => $token, 'repository' => $repository] = authenticator([
        'record' => $record->{$setter}($quota),
        'defaultRate' => 0,
    ]);

    expect(fn () => $auth->authenticate($token, keyContext()))
        ->toThrow(ApiKeyRejectionException::class, 'API key is not allowed');
    expect($repository->recordedUsages)->toBe([]);
})->with(['withRateLimitPerMinute', 'withRateLimitPerDay', 'withRateLimitPerMonth'])
    ->with([0, -1]);

it('authorizes the request before applying quota and skips usage on quota refusal', function (): void {
    $authorizer = Mockery::mock(KeyAuthorizerContract::class);
    $authorizer->shouldReceive('authorizeActor')->once()->ordered()->andReturn(AuthorizationDecisionData::allow());
    $authorizer->shouldReceive('scopesCreatorMayGrant')->once()->ordered()->andReturn(['items:read']);
    $authorizer->shouldReceive('authorizeScopes')->once()->ordered()->andReturn(AuthorizationDecisionData::allow());
    $authorizer->shouldReceive('rateLimit')->once()->ordered()->andReturn([]);
    $limiter = new FakeAttemptLimiter;
    $limiter->hit(RateLimitDecisionData::API_KEY_BUCKET_PREFIX.'00000000-0000-7000-8000-000000000001');
    ['auth' => $auth, 'token' => $token, 'repository' => $repository] = authenticator([
        'authorizer' => $authorizer,
        'limiter' => $limiter,
        'defaultRate' => 1,
    ]);

    try {
        $auth->authenticate($token, keyContext());
        $this->fail('Expected quota refusal.');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getStatusCode())->toBe(429)
            ->and($repository->recordedUsages)->toBe([]);
    }
});

it('enforces the inner restrictions of a previously double-encoded row', function (string $method, bool $isAllowed): void {
    $restrictions = json_encode(json_encode(['v' => 1, 'request' => ['methods' => ['GET']]], JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR);
    ['record' => $record] = authenticator();
    ['auth' => $auth, 'token' => $token] = authenticator(['record' => $record->withRestrictions($restrictions)]);
    $authenticate = fn () => $auth->authenticate($token, new KeyContextData(ip: null, method: $method, isPerimeterRequired: false));

    if ($isAllowed) {
        expect($authenticate()->record->publicId())->toBe($record->publicId());
    } else {
        expect($authenticate)->toThrow(ApiKeyRejectionException::class, 'API key is not allowed');
    }
})->with([['GET', true], ['POST', false]]);

it('verifies a valid version-one token when the row records a supported version-two shape', function (): void {
    $issued = makeCodec()->issue(tokenVersion: 1);
    $record = new InMemoryApiKeyRecord(keyPrefix: $issued->keyPrefix, keyHash: $issued->keyHash, tokenVersion: 2);
    ['auth' => $auth] = authenticator(['record' => $record]);

    expect($auth->authenticate($issued->plainText, keyContext())->record)->toBe($record);
});

it('allows a bound key only when the owner scopes and the live credential perimeter both allow the request', function (?string $organisationId): void {
    $issued = makeCodec()->issue();
    $ceilingPrincipalId = '0195d7a4-6bd6-7000-8000-000000000001';
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:write', 'files:read'],
        organisationId: $organisationId,
        ceilingPrincipalId: $ceilingPrincipalId,
    );
    $context = new KeyContextData(ip: '203.0.113.10', organisationId: $organisationId, isPerimeterRequired: $organisationId === null);
    $read = ScopeData::tryFromString('items:read');
    $write = ScopeData::tryFromString('items:write');
    $issuerScopes = ['items:read'];
    $authorizer = Mockery::mock(KeyAuthorizerContract::class);
    $authorizer->shouldReceive('authorizeActor')->with($record, $context)->times(3)->andReturn(new AuthorizationDecisionData(true));
    $authorizer->shouldReceive('scopesCreatorMayGrant')->times(3)->andReturn($issuerScopes);
    $authorizer->shouldReceive('authorizeScopes')->twice()->andReturn(new AuthorizationDecisionData(true));
    $hasIssuerScopes = Mockery::on(fn (ScopeSetData $scopes): bool => $scopes->values() === $issuerScopes);
    $authorizer->shouldReceive('authorizeCredentialCeiling')
        ->with($record, $hasIssuerScopes, $read, $context)->once()->andReturn(new AuthorizationDecisionData(true));
    $authorizer->shouldReceive('authorizeCredentialCeiling')
        ->with($record, $hasIssuerScopes, null, $context)->once()->andReturn(new AuthorizationDecisionData(false));
    $authorizer->shouldReceive('rateLimit')->with($record, $context)->once()->andReturn([]);
    ['auth' => $auth, 'token' => $token, 'repository' => $repository] = authenticator(['record' => $record, 'authorizer' => $authorizer]);

    $result = $auth->authenticate($token, $context, $read);
    expect($result->record->ceilingPrincipalId())->toBe($ceilingPrincipalId)
        ->and($result->grantedScopes->valuesOfferedToAuthorizer())->toBe($issuerScopes)
        ->and(fn () => $auth->authenticate($token, $context, $write))
        ->toThrow(ApiKeyRejectionException::class, ApiKeyRejectionException::insufficientScope('items:write')->getMessage());

    // The next authorization re-evaluates the perimeter even without legacy
    // resource restrictions or a route-specific coarse scope.
    expect(fn () => $auth->authenticate($token, $context))->toThrow(function (ApiKeyRejectionException $exception): void {
        expect($exception->errorCode())->toBe('request_not_allowed');
    })->and($repository->recordedUsages)->toHaveCount(1);
})->with([
    'tenant' => ['0195d7a4-6bd6-7000-8000-000000000002'],
    'installation' => [null],
]);

it('refuses invalid credential bindings before consulting product policy', function (
    ?string $storedOrganisationId,
    ?string $verifiedOrganisationId,
    ?string $ceilingPrincipalId,
    bool $isPerimeterRequired,
): void {
    $issued = makeCodec()->issue();
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        organisationId: $storedOrganisationId,
        ceilingPrincipalId: $ceilingPrincipalId,
    );
    $context = new KeyContextData(ip: '203.0.113.10', organisationId: $verifiedOrganisationId, isPerimeterRequired: $isPerimeterRequired);
    $authorizer = new FakeKeyAuthorizer(
        actor: new AuthorizationDecisionData(false, 'Product policy was consulted.'),
        credentialCeiling: new AuthorizationDecisionData(true),
    );
    $failures = new FakeAttemptLimiter;
    ['auth' => $auth, 'token' => $token] = authenticator([
        'record' => $record,
        'authorizer' => $authorizer,
        'failedLimiter' => new FailedAttemptLimiterService($failures, maxPerMinute: 1),
    ]);

    expect(fn () => $auth->authenticate($token, $context))->toThrow(function (ApiKeyRejectionException $exception): void {
        expect($exception->errorCode())->toBe('invalid_token')
            ->and($exception->getMessage())->toBe(ApiKeyRejectionException::invalidToken()->getMessage())
            ->and($exception->getHeaders())->toBe(ApiKeyRejectionException::invalidToken()->getHeaders());
    })->and($failures->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(0);
})->with([
    'different tenant' => ['0195d7a4-6bd6-7000-8000-000000000001', '0195d7a4-6bd6-7000-8000-000000000002', '0195d7a4-6bd6-7000-8000-000000000003', true],
    'tenant key in installation' => ['0195d7a4-6bd6-7000-8000-000000000001', null, '0195d7a4-6bd6-7000-8000-000000000003', false],
    'installation key in tenant' => [null, '0195d7a4-6bd6-7000-8000-000000000001', '0195d7a4-6bd6-7000-8000-000000000003', false],
    'invalid tenant' => ['invalid', 'invalid', '0195d7a4-6bd6-7000-8000-000000000003', true],
    'uppercase tenant' => ['0195D7A4-6BD6-7000-8000-000000000001', '0195D7A4-6BD6-7000-8000-000000000001', '0195d7a4-6bd6-7000-8000-000000000003', true],
    'tenant key missing ceiling' => ['0195d7a4-6bd6-7000-8000-000000000001', '0195d7a4-6bd6-7000-8000-000000000001', null, false],
    'installation perimeter missing ceiling' => [null, null, null, true],
    'invalid ceiling' => [null, null, 'invalid', false],
    'uppercase ceiling' => [null, null, '0195D7A4-6BD6-7000-8000-000000000003', false],
]);

it('authenticates a valid current secret and records usage', function (): void {
    $sideEffect = new class implements UsageSideEffectContract
    {
        public ?bool $wasFirstUse = null;

        public function afterRecorded(
            ApiKeyRecordContract $record,
            ?string $ip,
            ?string $userAgent,
            bool $wasFirstUse,
        ): void {
            $this->wasFirstUse = $wasFirstUse;
        }
    };

    $codec = makeCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read', 'items:write'],
    );
    $repository = new FakeApiKeyRepository([$record]);
    $limiter = new FakeAttemptLimiter;
    $auth = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $limiter,
        usageSideEffect: $sideEffect,
    );

    $result = $auth->authenticate($issued->plainText, keyContext());

    expect($result->record->id())->toBe('42')
        ->and($result->usedPreviousSecret)->toBeFalse()
        ->and($result->legacyMatcherClass)->toBeNull()
        ->and($result->grantedScopes->allows(ScopeData::tryFromString('items:read')))->toBeTrue()
        ->and($repository->recordedUsages)->toHaveCount(1)
        ->and($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(1)
        ->and($sideEffect->wasFirstUse)->toBeTrue();
});

it('reports the first use of a key once when several requests read it as never used', function (): void {
    $sideEffect = new class implements UsageSideEffectContract
    {
        /** @var list<bool> */
        public array $firstUses = [];

        public function afterRecorded(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, bool $wasFirstUse): void
        {
            $this->firstUses[] = $wasFirstUse;
        }
    };
    $codec = makeCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(id: '42', keyPrefix: $issued->keyPrefix, keyHash: $issued->keyHash, scopes: ['items:read']);
    $limiter = new FakeAttemptLimiter;
    // Each request reads the row before any of them stamped it, as racing workers do.
    $authenticate = fn () => (new ApiKeyAuthenticationService(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $limiter,
        usageSideEffect: $sideEffect,
    ))->authenticate($issued->plainText, keyContext());

    $authenticate();
    $authenticate();
    $authenticate();

    expect($sideEffect->firstUses)->toBe([true, false, false])
        ->and($limiter->lastDecaySeconds['api-keys:v1:key:00000000-0000-7000-8000-000000000001:first-use'])->toBe(86_400);
});

it('gives a key its own quota and first use when it gets the internal ID of an earlier key', function (): void {
    // A dedicated store outlives a restored or recreated database, where internal IDs start again.
    $limiter = new FakeAttemptLimiter;

    foreach (['018f0000-0000-7000-8000-000000000001', '018f0000-0000-7000-8000-000000000002'] as $publicId) {
        $issued = makeCodec()->issue();
        $sideEffect = Mockery::mock(UsageSideEffectContract::class);
        $sideEffect->expects('afterRecorded')->withArgs(static fn (ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, bool $wasFirstUse): bool => $wasFirstUse);
        $fixture = authenticator([
            'record' => new InMemoryApiKeyRecord(id: 1, publicId: $publicId, keyPrefix: $issued->keyPrefix, keyHash: $issued->keyHash, scopes: ['items:read'], rateLimitPerMonth: 1),
            'token' => $issued->plainText,
            'limiter' => $limiter,
            'usageSideEffect' => $sideEffect,
        ]);

        expect($fixture['auth']->authenticate($issued->plainText, keyContext())->record->publicId())->toBe($publicId)
            ->and($limiter->hitsFor("api-keys:v1:key:{$publicId}:month"))->toBe(1);
    }
});

it('authenticates a real Externa ek_+9+31 legacy token', function (): void {
    $matcher = RegexLegacyTokenMatcher::externaEkStyle(new DateTimeImmutable('2099-01-01T00:00:00+00:00'));
    $codec = new TokenCodecService(
        productPrefix: 'tst',
        environment: new FixedEnvironment(TokenEnvironmentEnum::Test),
        random: new FixedRandomSource('fixed-seed-for-deterministic-api-key-tests!!'),
        legacyMatchers: [$matcher],
    );
    $legacyPlain = 'ek_ABCDEFGHI'.str_repeat('y', 31);
    $record = new InMemoryApiKeyRecord(
        id: 'ek-1',
        keyPrefix: 'ek_ABCDEFGHI',
        keyHash: hash('sha256', $legacyPlain),
        scopes: ['items:read'],
    );
    $auth = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15T12:00:00+00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        defaultRateLimitPerMinute: 0,
    );

    $result = $auth->authenticate($legacyPlain, keyContext());

    expect($result->record->id())->toBe('ek-1')
        ->and($result->legacyMatcherClass)->toBe(RegexLegacyTokenMatcher::class)
        ->and($result->usedPreviousSecret)->toBeFalse();

    expect(fn () => $auth->authenticate('ek_ABCDEFGHI', keyContext()))
        ->toThrow(ApiKeyRejectionException::class);
});

it('accepts the previous secret inside the grace window (A3)', function (): void {
    $codec = makeCodec();
    $first = $codec->issue();
    $second = $codec->reissueForPrefix($first->keyPrefix);
    $now = new DateTimeImmutable('2026-01-15 12:00:00');

    $record = (new InMemoryApiKeyRecord(
        id: '7',
        keyPrefix: $first->keyPrefix,
        keyHash: $second->keyHash,
        scopes: ['items:read'],
    ))->withPrevious($first->keyHash, $now->modify('+1 hour'));

    $fixture = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'record' => $record,
        'token' => $first->plainText,
        'clock' => new FixedClock($now),
        'defaultRate' => 0,
    ]);

    $result = $fixture['auth']->authenticate($first->plainText, keyContext());

    expect($result->usedPreviousSecret)->toBeTrue()
        ->and($result->record->id())->toBe('7');
});

it('challenges a request without credentials without a Bearer error and still counts the refusal', function (): void {
    $failures = new FakeAttemptLimiter;
    $fixture = authenticator([
        'failedLimiter' => new FailedAttemptLimiterService($failures, maxPerMinute: 2),
    ]);
    $extractor = new BearerTokenService;
    $ip = '203.0.113.10';

    $challenge = function (Request $request) use ($extractor, $fixture): JsonResponse {
        try {
            $fixture['auth']->authenticate($extractor->fromRequest($request) ?? '', KeyContextService::fromRequest($request));
            $this->fail('expected an authentication refusal');
        } catch (ApiKeyRejectionException $rejection) {
            return $rejection->render();
        }
    };

    $missing = $challenge(Request::create('/', server: ['REMOTE_ADDR' => $ip]));
    $malformed = $challenge(Request::create('/', server: [
        'REMOTE_ADDR' => $ip,
        'HTTP_AUTHORIZATION' => 'Bearer malformed',
    ]));

    expect($missing->getStatusCode())->toBe(401)
        ->and($missing->headers->get('WWW-Authenticate'))->toBe('Bearer realm="api-keys"')
        ->and($missing->getData(true))->toBe($malformed->getData(true))
        ->and($malformed->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"')
        ->and($failures->hitsFor('api-keys:v1:failures:v4:'.$ip))->toBe(2);
});

it('returns identical invalid_token for format-miss and hash-miss (A2b)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    try {
        $fixture['auth']->authenticate('not-a-token', keyContext());
        $this->fail('expected format miss');
    } catch (ApiKeyRejectionException $formatMiss) {
        try {
            $fixture['auth']->authenticate($fixture['prefix'].str_repeat('x', 32), keyContext());
            $this->fail('expected hash miss');
        } catch (ApiKeyRejectionException $hashMiss) {
            expect($formatMiss->render()->getData(true))->toBe($hashMiss->render()->getData(true))
                ->and($formatMiss->render()->headers->get('WWW-Authenticate'))
                ->toBe($hashMiss->render()->headers->get('WWW-Authenticate'))
                ->and($formatMiss->errorCode())->toBe('invalid_token')
                ->and($hashMiss->errorCode())->toBe('invalid_token');
        }
    }
});

it('rejects with invalid_token and a dummy compare when the prefix has no candidates (A2)', function (): void {
    $fixture = authenticator([
        'repository' => new FakeApiKeyRepository([]),
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token')
            ->and($rejection->getMessage())->toBe('The API key is not valid.');
    }
});

it('denies revoked and expired keys after a successful match (A3b)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $now = $fixture['now'];

    $revokedOnly = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '42',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: ['items:read'],
            ))->withRevokedAt($now->modify('-1 hour')),
        ]),
        'token' => $fixture['token'],
        'clock' => $fixture['clock'],
        'defaultRate' => 0,
    ]);

    try {
        $revokedOnly['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected revoked rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token')
            ->and($rejection->getMessage())->toBe('The API key has been revoked.');
    }

    $expiredOnly = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '42',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: ['items:read'],
            ))->withExpiresAt($now->modify('-1 second')),
        ]),
        'token' => $fixture['token'],
        'clock' => $fixture['clock'],
        'defaultRate' => 0,
    ]);

    try {
        $expiredOnly['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected expired rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getMessage())->toBe('The API key has expired.');
    }

    $codec = makeCodec();
    $old = $codec->issue();
    $new = $codec->reissueForPrefix($old->keyPrefix);

    $revokedPrevious = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '9',
                keyPrefix: $old->keyPrefix,
                keyHash: $new->keyHash,
                scopes: ['items:read'],
            ))->withPrevious($old->keyHash, $now->modify('+2 hours'))
                ->withRevokedAt($now->modify('-1 minute')),
        ]),
        'token' => $old->plainText,
        'clock' => new FixedClock($now),
        'defaultRate' => 0,
    ]);

    expect(fn () => $revokedPrevious['auth']->authenticate($old->plainText, keyContext()))
        ->toThrow(ApiKeyRejectionException::class);
});

it('refuses a matched secret while the key is marked exposed', function (bool $isPrevious): void {
    $codec = makeCodec();
    $previous = $codec->issue();
    $current = $codec->reissueForPrefix($previous->keyPrefix);
    $now = new DateTimeImmutable('2026-01-15T12:00:00Z');
    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $current->keyPrefix,
        keyHash: $current->keyHash,
        scopes: ['items:read'],
    ))->withPrevious($previous->keyHash, $now->modify('+1 hour'))
        ->withExposedAt($now->modify('-2 hours'))
        ->withLastRotatedAt($now->modify('-1 hour'));
    $failures = new FakeAttemptLimiter;
    ['auth' => $auth, 'repository' => $repository] = authenticator([
        'record' => $record,
        'clock' => new FixedClock($now),
        'failedLimiter' => new FailedAttemptLimiterService($failures),
        'defaultRate' => 0,
    ]);

    expect(fn () => $auth->authenticate($isPrevious ? $previous->plainText : $current->plainText, keyContext()))
        ->toThrow(ApiKeyRejectionException::class, 'The API key is not valid.')
        ->and($failures->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(1)
        ->and($repository->recordedUsages)->toBe([]);
})->with(['current' => false, 'previous in grace' => true]);

it('keeps displaced secrets unusable when rotating an exposed key and clearing its marker', function (): void {
    $codec = makeCodec();
    $previous = $codec->issue();
    $exposed = $codec->reissueForPrefix($previous->keyPrefix);
    $now = new DateTimeImmutable('2026-01-15T12:00:00Z');
    $clock = new FixedClock($now);
    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $exposed->keyPrefix,
        keyHash: $exposed->keyHash,
        scopes: ['items:read'],
    ))->withPrevious($previous->keyHash, $now->modify('+1 hour'))
        ->withExposedAt($now->modify('-1 minute'));

    $rotation = (new RotationService)->rotate($record, $codec, $clock, graceHours: 24);
    $rotated = $record->withKeyHash($rotation->newKeyHash)
        ->withPrevious($rotation->previousKeyHash, $rotation->previousKeyValidUntil, $rotation->previousKeyPrefix)
        ->withExposedAt(null);
    ['auth' => $auth] = authenticator(['record' => $rotated, 'clock' => $clock, 'defaultRate' => 0]);

    expect($auth->authenticate($rotation->newPlainText, keyContext())->usedPreviousSecret)->toBeFalse()
        ->and(fn () => $auth->authenticate($exposed->plainText, keyContext()))
        ->toThrow(ApiKeyRejectionException::class, 'The API key is not valid.')
        ->and(fn () => $auth->authenticate($previous->plainText, keyContext()))
        ->toThrow(ApiKeyRejectionException::class, 'The API key is not valid.')
        ->and($rotation->previousKeyHash)->toBeNull()
        ->and($rotation->previousKeyValidUntil)->toBeNull()
        ->and($rotation->previousKeyPrefix)->toBeNull();
});

it('denies when the actor authorizer refuses (401 invalid_token)', function (): void {
    $fixture = authenticator([
        'authorizer' => (new FakeKeyAuthorizer)->denyActor('owner inactive'),
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token')
            ->and($rejection->getMessage())->toBe('owner inactive');
    }
});

it('checks IP before scopes when both would fail (A7)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: [],
    ))->withIpAllowlist(['198.51.100.1']);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token');
    }
});

it('treats a disallowed IP like a lookup miss for every key state (A7)', function (): void {
    $seed = authenticator();
    $previous = $seed['codec']->reissueForPrefix($seed['prefix']);
    $record = $seed['record']->withIpAllowlist(['198.51.100.0/24']);
    $inGrace = $record->withPrevious($previous->keyHash, $seed['now']->modify('+1 hour'));
    $elapsed = $seed['now']->modify('-1 second');
    $failures = new FakeAttemptLimiter;
    $cases = [
        [$record, $seed['token']],
        [$inGrace, $previous->plainText],
        [$record->withPrevious($previous->keyHash, $elapsed), $previous->plainText],
        [$record, $previous->plainText],
        [$record->withExpiresAt($elapsed), $seed['token']],
        [$record->withRevokedAt($elapsed), $seed['token']],
        [$record, $seed['codec']->issue()->plainText],
    ];

    foreach ($cases as [$candidate, $token]) {
        $fixture = authenticator([
            'record' => $candidate,
            'failedLimiter' => new FailedAttemptLimiterService($failures, maxPerMinute: count($cases)),
        ]);

        try {
            $fixture['auth']->authenticate($token, keyContext());
            $this->fail('expected invalid token');
        } catch (ApiKeyRejectionException $rejection) {
            $response = $rejection->render();
            expect($rejection->getMessage())->toBe('The API key is not valid.')
                ->and($rejection->errorCode())->toBe('invalid_token')
                ->and($response->getStatusCode())->toBe(401)
                ->and($response->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"');
        }
    }

    expect($failures->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(count($cases));
});

it('returns 403 insufficient_scope for empty scopes, never 401 (A8)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([
            new InMemoryApiKeyRecord(
                id: '42',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: [],
            ),
        ]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getStatusCode())->toBe(403)
            ->and($rejection->errorCode())->toBe('insufficient_scope');
    }
});

it('enforces required scope and authorizer ceiling (A6)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $required = ScopeData::tryFromString('items:write');

    $ok = $fixture['auth']->authenticate($fixture['token'], keyContext(), $required);
    expect($ok->grantedScopes->allows($required))->toBeTrue();

    try {
        $fixture['auth']->authenticate(
            $fixture['token'],
            keyContext(),
            ScopeData::tryFromString('files:read'),
        );
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('insufficient_scope')
            ->and($rejection->render()->getData(true)['scope'])->toBe('files:read');
    }

    $ceiling = authenticator([
        'authorizer' => (new FakeKeyAuthorizer)->denyScopes(),
        'defaultRate' => 0,
    ]);

    try {
        $ceiling['auth']->authenticate($ceiling['token'], keyContext(), ScopeData::tryFromString('items:read'));
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('insufficient_scope');
    }
});

it('rate-limits with default api-keys:v1:key:{publicId} bucket and rejects over limit (A17)', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'limiter' => $limiter,
        'defaultRate' => 2,
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());
    $fixture['auth']->authenticate($fixture['token'], keyContext());

    expect($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(2);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rate limit');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getStatusCode())->toBe(429)
            ->and($rejection->errorCode())->toBe('too_many_requests')
            ->and($rejection->render()->headers->get('Retry-After'))->not->toBeNull();
    }
});

it('uses the authorizer rate-limit decision when provided', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'limiter' => $limiter,
        'authorizer' => (new FakeKeyAuthorizer)->withRateLimits([
            new RateLimitDecisionData('custom-bucket', 1, 30),
        ]),
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());

    expect($limiter->hitsFor('custom-bucket'))->toBe(1)
        ->and($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(0);
});

it('skips rate limiting when default is 0 and authorizer returns null', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'limiter' => $limiter,
        'defaultRate' => 0,
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());

    expect($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(0);
});

it('throttles usage writes and bypasses on IP change (A12)', function (): void {
    $now = new DateTimeImmutable('2026-01-15 12:00:00');
    $codec = makeCodec();
    $issued = $codec->issue();

    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withLastUsed($now->modify('-10 seconds'), '203.0.113.10');

    $repository = new FakeApiKeyRepository([$record]);
    $auth = authenticator([
        'repository' => $repository,
        'record' => $record,
        'token' => $issued->plainText,
        'clock' => new FixedClock($now),
        'throttle' => 60,
        'bypassIp' => true,
        'defaultRate' => 0,
    ]);

    $auth['auth']->authenticate($issued->plainText, keyContext('203.0.113.10'));
    expect($repository->recordedUsages)->toHaveCount(0);

    $auth['auth']->authenticate($issued->plainText, keyContext('198.51.100.1'));
    expect($repository->recordedUsages)->toHaveCount(1);
});

it('never puts the presented token into rejection output (A14)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $token = $fixture['token'];

    foreach (['bad-token', $fixture['prefix'].str_repeat('0', 32)] as $presented) {
        try {
            $fixture['auth']->authenticate($presented, keyContext());
            $this->fail('expected rejection');
        } catch (ApiKeyRejectionException $rejection) {
            $json = json_encode($rejection->render()->getData(true), JSON_THROW_ON_ERROR);
            expect($rejection->getMessage())->not->toContain($token)
                ->and($json)->not->toContain($token)
                ->and(json_encode($rejection->__debugInfo()))->not->toContain($token);
        }
    }
});

it('builds AuthorizationDecisionData allow and deny helpers', function (): void {
    expect(AuthorizationDecisionData::allow()->allowed)->toBeTrue()
        ->and(AuthorizationDecisionData::allow()->denialMessage)->toBeNull()
        ->and(AuthorizationDecisionData::deny('nope')->allowed)->toBeFalse()
        ->and(AuthorizationDecisionData::deny('nope')->denialMessage)->toBe('nope');
});

it('keeps the first matching candidate when several share a prefix', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    $valid = new InMemoryApiKeyRecord(
        id: 'first',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:read'],
    );
    $revokedDuplicate = (new InMemoryApiKeyRecord(
        id: 'second',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:read'],
    ))->withRevokedAt($fixture['now']->modify('-1 minute'));

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$valid, $revokedDuplicate]),
        'token' => $fixture['token'],
        'clock' => $fixture['clock'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext());
    expect($result->record->id())->toBe('first');
});

it('treats expiresAt equal to now as expired', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '42',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: ['items:read'],
            ))->withExpiresAt($fixture['now']),
        ]),
        'token' => $fixture['token'],
        'clock' => $fixture['clock'],
        'defaultRate' => 0,
    ]);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected expired');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getMessage())->toBe('The API key has expired.');
    }
});

it('denies a null client IP against a non-empty allowlist', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '42',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: ['items:read'],
            ))->withIpAllowlist(['203.0.113.10']),
        ]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext(null));
        $this->fail('expected ip denial');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token');
    }
});

it('maps authorizer scope denial without a required scope to noUsableScopes', function (): void {
    $fixture = authenticator([
        'authorizer' => (new FakeKeyAuthorizer)->denyScopes(),
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('insufficient_scope')
            ->and($rejection->getMessage())->toBe('The API key holds no scopes.');
    }
});

it('prefers the record rate_limit_per_minute over the package default', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator(['defaultRate' => 0]);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '99',
                keyPrefix: $fixture['prefix'],
                keyHash: $fixture['hash'],
                scopes: ['items:read'],
            ))->withRateLimitPerMinute(1),
        ]),
        'token' => $fixture['token'],
        'limiter' => $limiter,
        'defaultRate' => 0,
    ]);

    $auth['auth']->authenticate($fixture['token'], keyContext());
    expect($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(1);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rate limit');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('too_many_requests');
    }
});

it('flags usedPreviousSecret only for previous-hash matches', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $current = $fixture['auth']->authenticate($fixture['token'], keyContext());
    expect($current->usedPreviousSecret)->toBeFalse();

    $codec = makeCodec();
    $first = $codec->issue();
    $second = $codec->reissueForPrefix($first->keyPrefix);
    $now = new DateTimeImmutable('2026-01-15 12:00:00');

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([
            (new InMemoryApiKeyRecord(
                id: '7',
                keyPrefix: $first->keyPrefix,
                keyHash: $second->keyHash,
                scopes: ['items:read'],
            ))->withPrevious($first->keyHash, $now->modify('+1 hour')),
        ]),
        'token' => $first->plainText,
        'clock' => new FixedClock($now),
        'defaultRate' => 0,
    ]);

    expect($auth['auth']->authenticate($first->plainText, keyContext())->usedPreviousSecret)->toBeTrue();
});

it('records usage after the throttle window elapses', function (): void {
    $now = new DateTimeImmutable('2026-01-15 12:00:00');
    $codec = makeCodec();
    $issued = $codec->issue();

    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withLastUsed($now->modify('-61 seconds'), '203.0.113.10');

    $repository = new FakeApiKeyRepository([$record]);
    $auth = authenticator([
        'repository' => $repository,
        'token' => $issued->plainText,
        'clock' => new FixedClock($now),
        'throttle' => 60,
        'bypassIp' => false,
        'defaultRate' => 0,
    ]);

    $auth['auth']->authenticate($issued->plainText, keyContext('203.0.113.10'));
    expect($repository->recordedUsages)->toHaveCount(1);
});

it('runs performDummyMatch when no candidates match the prefix', function (): void {
    $probe = new DummyMatchProbe;
    $fixture = authenticator([
        'repository' => new FakeApiKeyRepository([]),
        'defaultRate' => 0,
        'probe' => $probe,
    ]);

    expect($probe->calls)->toBe(0);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException) {
        expect($probe->calls)->toBe(1);
    }
});

it('narrows grantedScopes to the owner ceiling before highest-per-resource (A6)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);

    // Key stores only write; owner demoted to read — must keep items:read, not 403.
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:write'],
    );

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'authorizer' => (new FakeKeyAuthorizer)->withCreatorMayGrant(['items:read']),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext());

    expect($result->grantedScopes->values())->toBe(['items:read'])
        ->and($result->grantedScopes->allows(ScopeData::tryFromString('items:read')))->toBeTrue()
        ->and($result->grantedScopes->allows(ScopeData::tryFromString('items:write')))->toBeFalse();
});

it('dedupes grantedScopes when stored read+write both demote to read', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:read', 'items:write'],
    );

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'authorizer' => (new FakeKeyAuthorizer)->withCreatorMayGrant(['items:read']),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext());

    expect($result->grantedScopes->values())->toBe(['items:read']);
});

it('fail-closes when the key has no owner and no creator', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:read'],
    ))->withOwnerIdentifier(null)->withCreatedByIdentifier(null);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('insufficient_scope');
    }
});

it('keeps authentication when recordUsage throws (audit stamp must not 500)', function (): void {
    $reported = [];
    $fixture = authenticator(['defaultRate' => 0]);

    $matching = authenticator([
        'repository' => new class($fixture['hash'], $fixture['prefix']) implements ApiKeyRepositoryContract
        {
            public function __construct(private string $hash, private string $prefix) {}

            public function findCandidatesByPrefix(string $keyPrefix): iterable
            {
                return [new InMemoryApiKeyRecord(
                    id: '42',
                    keyPrefix: $this->prefix,
                    keyHash: $this->hash,
                    scopes: ['items:read'],
                )];
            }

            public function findByPublicId(string $publicId): ?ApiKeyRecordContract
            {
                return null;
            }

            public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
            {
                return [];
            }

            public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
            {
                return false;
            }

            public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
            {
                return true;
            }

            public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void {}

            public function findActiveLegacy(): iterable
            {
                return [];
            }

            public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void
            {
                throw new RuntimeException('usage write failed');
            }
        },
        'token' => $fixture['token'],
        'defaultRate' => 0,
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        },
    ]);

    $result = $matching['auth']->authenticate($fixture['token'], keyContext());

    expect($result->record->id())->toBe('42')
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(RuntimeException::class);
});

it('never leaks the presented token via SensitiveParameter in traces (A14)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $token = $fixture['token'];

    $assertClean = function (Throwable $exception) use ($token): void {
        expect($exception->getMessage())->not->toContain($token)
            ->and($exception->getTraceAsString())->not->toContain($token);

        try {
            expect(serialize($exception))->not->toContain($token);
        } catch (Exception $serializationFailure) {
            // Trace frames hold SensitiveParameterValue, which PHP refuses to serialize.
            expect($serializationFailure->getMessage())->toContain('SensitiveParameterValue');
        }

        foreach ($exception->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                if ($argument instanceof SensitiveParameterValue) {
                    continue;
                }

                if (is_string($argument)) {
                    expect($argument)->not->toBe($token);
                }
            }
        }
    };

    try {
        $fixture['auth']->authenticate($token.'-bad', keyContext());
        $this->fail('expected rejection');
    } catch (ApiKeyRejectionException $rejection) {
        $assertClean($rejection);
    }

    $exploding = authenticator([
        'repository' => new class implements ApiKeyRepositoryContract
        {
            public function findCandidatesByPrefix(string $keyPrefix): iterable
            {
                throw new RuntimeException('repository boom');
            }

            public function findByPublicId(string $publicId): ?ApiKeyRecordContract
            {
                return null;
            }

            public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
            {
                return [];
            }

            public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
            {
                return false;
            }

            public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
            {
                return true;
            }

            public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void {}

            public function findActiveLegacy(): iterable
            {
                return [];
            }

            public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void {}
        },
        'token' => $token,
        'defaultRate' => 0,
    ]);

    try {
        $exploding['auth']->authenticate($token, keyContext());
        $this->fail('expected repository boom');
    } catch (RuntimeException $exception) {
        $assertClean($exception);
    }
});

it('applies the pre-auth failed-attempt limiter on 401 paths (A15)', function (): void {
    $limiter = new FakeAttemptLimiter;
    $failed = new FailedAttemptLimiterService($limiter, maxPerMinute: 2);
    $fixture = authenticator([
        'failedLimiter' => $failed,
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate('bad-1', keyContext('203.0.113.10'));
    } catch (ApiKeyRejectionException) {
    }

    try {
        $fixture['auth']->authenticate('bad-2', keyContext('203.0.113.10'));
    } catch (ApiKeyRejectionException) {
    }

    expect($limiter->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(2);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));
        $this->fail('expected rate limit');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('too_many_requests')
            ->and($rejection->getStatusCode())->toBe(429);
    }
});

it('counts revoked and expired credentials and other unusable tokens as failed attempts', function (): void {
    $bucket = 'api-keys:v1:failures:v4:203.0.113.10';
    $now = new DateTimeImmutable('2026-01-15 12:00:00');

    $assertHit = function (callable $build) use ($bucket): void {
        $limiter = new FakeAttemptLimiter;
        $build($limiter);
        expect($limiter->hitsFor($bucket))->toBe(1);
    };

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $auth = authenticator([
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate('not-a-token', keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $auth = authenticator([
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate($auth['prefix'].str_repeat('x', 32), keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $base = authenticator(['defaultRate' => 0, 'clock' => new FixedClock($now)]);
        $auth = authenticator([
            'repository' => new FakeApiKeyRepository([
                (new InMemoryApiKeyRecord(
                    id: '42',
                    keyPrefix: $base['prefix'],
                    keyHash: $base['hash'],
                    scopes: ['items:read'],
                ))->withRevokedAt($now->modify('-1 minute')),
            ]),
            'token' => $base['token'],
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate($base['token'], keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $base = authenticator(['defaultRate' => 0, 'clock' => new FixedClock($now)]);
        $auth = authenticator([
            'repository' => new FakeApiKeyRepository([
                (new InMemoryApiKeyRecord(
                    id: '42',
                    keyPrefix: $base['prefix'],
                    keyHash: $base['hash'],
                    scopes: ['items:read'],
                ))->withExpiresAt($now->modify('-1 second')),
            ]),
            'token' => $base['token'],
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate($base['token'], keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $auth = authenticator([
            'authorizer' => (new FakeKeyAuthorizer)->denyActor('gone'),
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate($auth['token'], keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });

    $assertHit(function (FakeAttemptLimiter $limiter) use ($now): void {
        $auth = authenticator([
            'repository' => new FakeApiKeyRepository([]),
            'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
            'defaultRate' => 0,
            'clock' => new FixedClock($now),
        ]);

        try {
            $auth['auth']->authenticate($auth['token'], keyContext());
        } catch (ApiKeyRejectionException) {
        }
    });
});

it('pins constructor defaults for throttle, IP bypass, and rate limit', function (): void {
    $now = new DateTimeImmutable('2026-01-15 12:00:00');
    $codec = makeCodec();
    $issued = $codec->issue();
    $limiter = new FakeAttemptLimiter;

    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withLastUsed($now->modify('-59 seconds'), '203.0.113.10');

    $repository = new FakeApiKeyRepository([$record]);
    $auth = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock($now),
        attemptLimiter: $limiter,
    );

    // Default throttle 60: 59s elapsed, same IP → no usage write (kills Decrement 60→59).
    $auth->authenticate($issued->plainText, keyContext('203.0.113.10'));
    expect($repository->recordedUsages)->toHaveCount(0)
        ->and($limiter->lastDecaySeconds['api-keys:v1:key:00000000-0000-7000-8000-000000000001'])->toBe(60);

    // Exactly 60s elapsed must record under default 60 (kills Increment 60→61).
    $boundaryRecord = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    ))->withLastUsed($now->modify('-60 seconds'), '203.0.113.10');
    $boundaryRepo = new FakeApiKeyRepository([$boundaryRecord]);
    $atBoundary = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $boundaryRepo,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock($now),
        attemptLimiter: new FakeAttemptLimiter,
    );
    $atBoundary->authenticate($issued->plainText, keyContext('203.0.113.10'));
    expect($boundaryRepo->recordedUsages)->toHaveCount(1);

    // Default bypassThrottleOnIpChange true: IP change records inside the window.
    $auth->authenticate($issued->plainText, keyContext('198.51.100.1'));
    expect($repository->recordedUsages)->toHaveCount(1);

    // Fresh limiter for the default rate=60 ceiling (tooMany when hits >= 60).
    $rateLimiter = new FakeAttemptLimiter;
    $rateAuth = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read', 'items:write', 'files:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock($now),
        attemptLimiter: $rateLimiter,
    );

    for ($i = 0; $i < 60; $i++) {
        $rateAuth->authenticate($issued->plainText, keyContext('198.51.100.1'));
    }
    expect($rateLimiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(60);

    try {
        $rateAuth->authenticate($issued->plainText, keyContext('198.51.100.1'));
        $this->fail('expected rate limit');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getStatusCode())->toBe(429)
            ->and($rejection->render()->headers->get('X-RateLimit-Remaining'))->toBe('0');
    }
});

it('falls back to createdBy when owner is null for the ceiling', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:write', 'files:read'],
    ))->withOwnerIdentifier(null)->withCreatedByIdentifier(99);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'authorizer' => (new FakeKeyAuthorizer)->withCreatorMayGrant(['items:read']),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext());

    expect($result->grantedScopes->values())->toBe(['items:read']);
});

it('prefers owner over createdBy when both are set (coalesce left is load-bearing)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $record = (new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:write', 'files:read'],
    ))->withOwnerIdentifier(1)->withCreatedByIdentifier(99);

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'authorizer' => (new FakeKeyAuthorizer)->withCreatorMayGrantById([
            1 => ['items:read'],
            99 => ['items:write', 'items:read', 'files:read'],
        ]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext());

    // Owner ceiling wins → demote to items:read; createdBy alone would keep write+files.
    expect($result->grantedScopes->values())->toBe(['items:read']);
});

it('passes the real client IP into the allowlist (null coalesce is load-bearing)', function (): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $fixture['prefix'],
        keyHash: $fixture['hash'],
        scopes: ['items:read'],
        ipAllowlist: ['203.0.113.10'],
    );

    $auth = authenticator([
        'repository' => new FakeApiKeyRepository([$record]),
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    $result = $auth['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));
    expect($result->record->id())->toBe('42');

    try {
        $auth['auth']->authenticate($fixture['token'], keyContext('198.51.100.1'));
        $this->fail('expected IP denial');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token');
    }
});

it('does not invoke the exception reporter when usageSideEffect is null', function (): void {
    $reported = [];
    $fixture = authenticator([
        'defaultRate' => 0,
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        },
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());

    expect($reported)->toBe([]);
});

it('reports usage failures via the Laravel report() helper when no reporter is wired', function (): void {
    Exceptions::fake();
    $fixture = authenticator(['defaultRate' => 0]);

    $matching = authenticator([
        'repository' => new class($fixture['hash'], $fixture['prefix']) implements ApiKeyRepositoryContract
        {
            public function __construct(private string $hash, private string $prefix) {}

            public function findCandidatesByPrefix(string $keyPrefix): iterable
            {
                return [new InMemoryApiKeyRecord(
                    id: '42',
                    keyPrefix: $this->prefix,
                    keyHash: $this->hash,
                    scopes: ['items:read'],
                )];
            }

            public function findByPublicId(string $publicId): ?ApiKeyRecordContract
            {
                return null;
            }

            public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
            {
                return [];
            }

            public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
            {
                return false;
            }

            public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
            {
                return true;
            }

            public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void {}

            public function findActiveLegacy(): iterable
            {
                return [];
            }

            public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void
            {
                throw new RuntimeException('usage write failed');
            }
        },
        'token' => $fixture['token'],
        'defaultRate' => 0,
    ]);

    // No exceptionReporter — exercise the function_exists('report') fallback.
    $result = $matching['auth']->authenticate($fixture['token'], keyContext());
    expect($result->record->id())->toBe('42');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'usage write failed');
});

it('asserts remaining=0 on the pre-auth failed-attempt 429', function (): void {
    $limiter = new FakeAttemptLimiter;
    $failed = new FailedAttemptLimiterService($limiter, maxPerMinute: 1);
    $fixture = authenticator([
        'failedLimiter' => $failed,
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate('bad', keyContext('203.0.113.10'));
    } catch (ApiKeyRejectionException) {
    }

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));
        $this->fail('expected rate limit');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->render()->headers->get('X-RateLimit-Remaining'))->toBe('0');
    }
});

it('does not count repository exceptions as failed attempts', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'repository' => new class implements ApiKeyRepositoryContract
        {
            public function findCandidatesByPrefix(string $keyPrefix): iterable
            {
                throw new RuntimeException('db down');
            }

            public function findByPublicId(string $publicId): ?ApiKeyRecordContract
            {
                return null;
            }

            public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
            {
                return [];
            }

            public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
            {
                return false;
            }

            public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
            {
                return true;
            }

            public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void {}

            public function findActiveLegacy(): iterable
            {
                return [];
            }

            public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void {}
        },
        'failedLimiter' => new FailedAttemptLimiterService($limiter, 20),
        'defaultRate' => 0,
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected repository boom');
    } catch (RuntimeException) {
        expect($limiter->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(0);
    }
});

it('counts IP denials against the failure budget and leaves authenticated requests uncounted', function (): void {
    $bucket = 'api-keys:v1:failures:v4:203.0.113.10';
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'failedLimiter' => new FailedAttemptLimiterService($limiter, maxPerMinute: 1),
        'defaultRate' => 0,
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));
    $fixture['auth']->authenticate($fixture['token'], keyContext('203.0.113.10'));

    expect($limiter->hitsFor($bucket))->toBe(0);

    $allowlisted = authenticator([
        'record' => $fixture['record']->withIpAllowlist(['198.51.100.0/24']),
        'failedLimiter' => new FailedAttemptLimiterService($limiter, maxPerMinute: 1),
        'defaultRate' => 0,
    ]);

    try {
        $allowlisted['auth']->authenticate($allowlisted['token'], keyContext('203.0.113.10'));
        $this->fail('expected invalid_token');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->errorCode())->toBe('invalid_token')
            ->and($limiter->hitsFor($bucket))->toBe(1);
    }
});

it('does not count a request refused by the per-key limit against that limit', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator(['limiter' => $limiter, 'defaultRate' => 1]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());

    foreach (range(1, 3) as $refusedAttempt) {
        expect(fn () => $fixture['auth']->authenticate($fixture['token'], keyContext()))
            ->toThrow(ApiKeyRejectionException::class);
    }

    expect($limiter->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(1);
});

it('accepts exactly the token versions it can verify', function (int $tokenVersion, bool $isAccepted): void {
    $fixture = authenticator(['defaultRate' => 0]);
    $versioned = authenticator([
        'record' => $fixture['record']->withTokenVersion($tokenVersion),
        'defaultRate' => 0,
    ]);

    $outcome = fn () => $versioned['auth']->authenticate($versioned['token'], keyContext());

    if ($isAccepted) {
        expect($outcome()->record->tokenVersion())->toBe($tokenVersion);

        return;
    }

    expect($outcome)->toThrow(ApiKeyRejectionException::class, 'The API key is not valid.');
})->with([
    'legacy 0' => [0, true],
    'canonical 1' => [1, true],
    'checksummed 2' => [2, true],
    'unknown 3' => [3, false],
    'negative' => [-1, false],
]);

it('skips omitted quota windows when the package minute default is disabled', function (): void {
    $limiter = new FakeAttemptLimiter;
    ['auth' => $auth, 'token' => $token] = authenticator(['limiter' => $limiter, 'defaultRate' => 0]);

    $auth->authenticate($token, keyContext());

    expect($limiter->lastDecaySeconds)->toBe([]);
});

it('gives back the hits it took on earlier windows when a later window refuses', function (): void {
    $limiter = new FakeAttemptLimiter;
    $fixture = authenticator([
        'limiter' => $limiter,
        'authorizer' => (new FakeKeyAuthorizer)->withRateLimits([
            new RateLimitDecisionData('minute-bucket', 5, 60),
            new RateLimitDecisionData('day-bucket', 1, 86_400),
        ]),
    ]);

    $fixture['auth']->authenticate($fixture['token'], keyContext());

    expect(fn () => $fixture['auth']->authenticate($fixture['token'], keyContext()))
        ->toThrow(ApiKeyRejectionException::class);

    expect($limiter->hitsFor('minute-bucket'))->toBe(1)
        ->and($limiter->hitsFor('day-bucket'))->toBe(1);
});

it('answers rate_limited, never the real outcome, once the failed-attempt bucket is full', function (?string $clientIp, string $bucket): void {
    $failures = new FakeAttemptLimiter;
    $fixture = authenticator([
        'failedLimiter' => new FailedAttemptLimiterService($failures, maxPerMinute: 2),
        'defaultRate' => 0,
    ]);
    $outcome = function (string $token) use ($fixture, $clientIp): string {
        try {
            $fixture['auth']->authenticate($token, keyContext($clientIp));

            return 'authenticated';
        } catch (ApiKeyRejectionException $rejection) {
            return $rejection->errorCode();
        }
    };

    expect($outcome($fixture['token']))->toBe('authenticated')
        ->and($outcome('bad-1'))->toBe('invalid_token')
        ->and($outcome('bad-2'))->toBe('invalid_token')
        ->and($outcome('bad-3'))->toBe('too_many_requests')
        // A correct key is not revealed while the bucket is full.
        ->and($outcome($fixture['token']))->toBe('too_many_requests')
        ->and($failures->hitsFor($bucket))->toBe(2);
})->with([
    'known address' => ['203.0.113.10', 'api-keys:v1:failures:v4:203.0.113.10'],
    'unresolved address' => [null, 'api-keys:v1:failures:unknown'],
]);

it('refuses a rate-limit window shorter than one second', function (int $decaySeconds): void {
    expect(fn () => new RateLimitDecisionData('bucket', 10, $decaySeconds))
        ->toThrow(InvalidArgumentException::class, 'decaySeconds');
})->with([0, -5]);

it('answers a typed 503 when the attempt store is down, and reports the cause', function (string $whichLimiter): void {
    $reported = [];
    $down = new UnavailableAttemptLimiter;
    $fixture = authenticator([
        'limiter' => $whichLimiter === 'per-key limits' ? $down : new FakeAttemptLimiter,
        'failedLimiter' => $whichLimiter === 'failed-attempt brake' ? new FailedAttemptLimiterService($down) : null,
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception->getMessage();
        },
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext());
        $this->fail('expected service_unavailable');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->getStatusCode())->toBe(503)
            ->and($rejection->errorCode())->toBe('service_unavailable')
            ->and($rejection->render()->getData(true))->toBe([
                'message' => 'API key verification is temporarily unavailable.',
                'error' => 'service_unavailable',
            ])
            ->and($reported)->toBe(['attempt store down']);
    }
})->with(['failed-attempt brake', 'per-key limits']);

it('names the required scope when the key holds no usable scopes', function (): void {
    $seed = authenticator();
    $fixture = authenticator([
        'defaultRate' => 0,
        'record' => new InMemoryApiKeyRecord(id: '42', keyPrefix: $seed['prefix'], keyHash: $seed['hash'], scopes: ['unknown:scope']),
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext(), ScopeData::tryFromString('items:read'));
        $this->fail('expected insufficient_scope');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->render()->headers->get('WWW-Authenticate'))->toBe('Bearer error="insufficient_scope", scope="items:read"')
            ->and($rejection->render()->getData(true)['scope'])->toBe('items:read');
    }
});

/**
 * Laravel's `array` cast reads JSON that does not decode as null, and a null
 * allowlist or null restrictions mean "no restriction". Products therefore pass
 * the columns as stored and the authenticator decodes them, failing closed.
 *
 * @return array{0: string, 1: list<string>}
 */
function authenticateWithStoredColumn(string $column, mixed $stored, string $ip = '203.0.113.10'): array
{
    $reported = [];
    $seed = authenticator();
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $seed['prefix'],
        keyHash: $seed['hash'],
        scopes: $column === 'scopes' ? $stored : '["items:read"]',
        ipAllowlist: $column === 'ip_allowlist' ? $stored : null,
        restrictions: $column === 'restrictions' ? $stored : null,
    );
    $fixture = authenticator([
        'record' => $record,
        'defaultRate' => 0,
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception::class.': '.$exception->getMessage();
        },
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext($ip));

        return ['authenticated', $reported];
    } catch (ApiKeyRejectionException $rejection) {
        return [$rejection->errorCode(), $reported];
    }
}

it('denies and reports a stored JSON column that does not decode', function (string $column, string $errorCode): void {
    [$outcome, $reported] = authenticateWithStoredColumn($column, '{"broken');

    expect($outcome)->toBe($errorCode)
        ->and($reported)->toBe([
            "UnexpectedValueException: The stored {$column} of API key 00000000-0000-7000-8000-000000000001 is not valid JSON: the key is denied.",
        ]);
})->with([
    'ip allowlist' => ['ip_allowlist', 'invalid_token'],
    'restrictions' => ['restrictions', 'request_not_allowed'],
    'scopes' => ['scopes', 'insufficient_scope'],
]);

it('redacts the credential record in reported authentication trace frames', function (): void {
    $record = authenticator()['record']->withScopes('{"broken');
    $reported = [];
    $fixture = authenticator([
        'record' => $record,
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        },
    ]);
    $priorSetting = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $fixture['auth']->authenticate($fixture['token'], keyContext()))
            ->toThrow(ApiKeyRejectionException::class);
        expect($reported)->toHaveCount(1);

        foreach (['decodedStoredJson', 'resolveGrantedScopes'] as $method) {
            $frame = array_find($reported[0]->getTrace(), fn (array $frame): bool => $frame['function'] === $method);
            expect($frame['args'][0])->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($frame['args'][0]->getValue())->toBe($record);
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $priorSetting);
    }
});

it('treats an empty stored string as JSON that does not decode', function (string $column): void {
    [$outcome, $reported] = authenticateWithStoredColumn($column, '');

    expect($outcome)->not->toBe('authenticated')
        ->and($reported)->toHaveCount(1);
})->with(['ip_allowlist', 'restrictions', 'scopes']);

it('decodes stored JSON columns and applies them', function (): void {
    expect(authenticateWithStoredColumn('ip_allowlist', '["203.0.113.10"]'))->toBe(['authenticated', []])
        ->and(authenticateWithStoredColumn('ip_allowlist', '["203.0.113.10"]', '198.51.100.1'))->toBe(['invalid_token', []])
        ->and(authenticateWithStoredColumn('restrictions', '{"v":1,"request":{"methods":["POST"]}}'))->toBe(['request_not_allowed', []])
        ->and(authenticateWithStoredColumn('scopes', '["items:read"]'))->toBe(['authenticated', []]);
});

it('reads only a SQL NULL as no restriction, and decoded arrays as before', function (): void {
    expect(authenticateWithStoredColumn('ip_allowlist', null))->toBe(['authenticated', []])
        ->and(authenticateWithStoredColumn('restrictions', null))->toBe(['authenticated', []])
        ->and(authenticateWithStoredColumn('ip_allowlist', ['198.51.100.1']))->toBe(['invalid_token', []]);
});

it('denies and reports a stored JSON null, which is not SQL NULL', function (string $column, string $errorCode): void {
    [$outcome, $reported] = authenticateWithStoredColumn($column, 'null');

    expect($outcome)->toBe($errorCode)
        ->and($reported)->toBe([
            "UnexpectedValueException: The stored {$column} of API key 00000000-0000-7000-8000-000000000001 is JSON null; only SQL NULL means no restriction: the key is denied.",
        ]);
})->with([
    'ip allowlist' => ['ip_allowlist', 'invalid_token'],
    'restrictions' => ['restrictions', 'request_not_allowed'],
    'scopes' => ['scopes', 'insufficient_scope'],
]);

it('denies a corrupted JSON column read from an Eloquent model as the contract asks, which its array cast would hide', function (): void {
    Schema::create('api_keys', function (Blueprint $table): void {
        $table->id();
        $table->json('scopes');
        $table->json('ip_allowlist')->nullable();
        $table->json('restrictions')->nullable();
    });
    // SQLite stores the text as is; MySQL and PostgreSQL reject it, but a corrupted row can come from elsewhere.
    DB::table('api_keys')->insert([
        'scopes' => '["items:read"]',
        'ip_allowlist' => '["203.0.113.10"',
        'restrictions' => null,
    ]);
    $model = new class extends Model
    {
        protected $table = 'api_keys';

        protected function casts(): array
        {
            return ['scopes' => 'array', 'ip_allowlist' => 'array', 'restrictions' => 'array'];
        }
    };
    $stored = $model->newQuery()->firstOrFail();

    // The cast the product keeps for its own code reads the corrupted allowlist as "allow every IP".
    expect($stored->ip_allowlist)->toBeNull();

    // ApiKeyRecordContract::rawIpAllowlist() as documented: the column as stored.
    [$outcome, $reported] = authenticateWithStoredColumn('ip_allowlist', $stored->getRawOriginal('ip_allowlist'));

    expect($outcome)->toBe('invalid_token')
        ->and($reported)->toHaveCount(1);
});

it('names the required scope when the stored scopes do not decode', function (): void {
    $seed = authenticator();
    $fixture = authenticator([
        'defaultRate' => 0,
        'record' => new InMemoryApiKeyRecord(id: '42', keyPrefix: $seed['prefix'], keyHash: $seed['hash'], scopes: '{"broken'),
        'exceptionReporter' => function (Throwable $exception): void {},
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext(), ScopeData::tryFromString('items:read'));
        $this->fail('expected insufficient_scope');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->render()->headers->get('WWW-Authenticate'))->toBe('Bearer error="insufficient_scope", scope="items:read"')
            ->and($rejection->render()->getData(true)['scope'])->toBe('items:read');
    }
});

it('denies and reports a stored JSON object where a list is expected', function (string $column, string $stored, string $errorCode): void {
    [$outcome, $reported] = authenticateWithStoredColumn($column, $stored);

    expect($outcome)->toBe($errorCode)
        ->and($reported)->toBe([
            "UnexpectedValueException: The stored {$column} of API key 00000000-0000-7000-8000-000000000001 is not a JSON list: the key is denied.",
        ]);
})->with([
    'empty object as ip allowlist' => ['ip_allowlist', '{}', 'invalid_token'],
    'numbered object as ip allowlist' => ['ip_allowlist', '{"0":"203.0.113.10"}', 'invalid_token'],
    'empty object as scopes' => ['scopes', '{}', 'insufficient_scope'],
    'numbered object as scopes' => ['scopes', '{"0":"items:read"}', 'insufficient_scope'],
    'string as ip allowlist' => ['ip_allowlist', '"203.0.113.10"', 'invalid_token'],
]);

it('denies stored restrictions without version 1', function (string $stored): void {
    expect(authenticateWithStoredColumn('restrictions', $stored)[0])->toBe('request_not_allowed');
})->with(['{}', '[]', '{"request":{}}']);

it('still reads an empty JSON list as an open allowlist, and a version-1 object as restrictions', function (): void {
    expect(authenticateWithStoredColumn('ip_allowlist', '[]'))->toBe(['authenticated', []])
        ->and(authenticateWithStoredColumn('restrictions', '{"v":1}'))->toBe(['authenticated', []]);
});

it('denies stored restrictions whose nested shape is not recognised, and accepts an empty request object', function (): void {
    expect(authenticateWithStoredColumn('restrictions', '{"v":1,"request":[]}')[0])->toBe('request_not_allowed')
        ->and(authenticateWithStoredColumn('restrictions', '{"v":1,"request":{"methods":{}}}')[0])->toBe('request_not_allowed')
        ->and(authenticateWithStoredColumn('restrictions', '{"v":1,"resources":{}}')[0])->toBe('request_not_allowed')
        ->and(authenticateWithStoredColumn('restrictions', '{"v":1,"request":{}}'))->toBe(['authenticated', []]);
});

it('tells SQL NULL from a JSON null literal through an Eloquent model read as the contract asks', function (): void {
    Schema::create('api_keys', function (Blueprint $table): void {
        $table->id();
        $table->json('ip_allowlist')->nullable();
    });
    DB::table('api_keys')->insert([['ip_allowlist' => null], ['ip_allowlist' => 'null']]);
    $model = new class extends Model
    {
        protected $table = 'api_keys';

        protected function casts(): array
        {
            return ['ip_allowlist' => 'array'];
        }
    };
    [$sqlNull, $jsonNull] = $model->newQuery()->orderBy('id')->get()->all();

    // The cast reads both as PHP null; only the raw value tells them apart.
    expect($sqlNull->ip_allowlist)->toBeNull()
        ->and($jsonNull->ip_allowlist)->toBeNull()
        ->and(authenticateWithStoredColumn('ip_allowlist', $sqlNull->getRawOriginal('ip_allowlist')))->toBe(['authenticated', []]);

    [$outcome, $reported] = authenticateWithStoredColumn('ip_allowlist', $jsonNull->getRawOriginal('ip_allowlist'));

    expect($outcome)->toBe('invalid_token')
        ->and($reported)->toHaveCount(1);
});

it('denies stored request list fields holding JSON null', function (string $field): void {
    expect(authenticateWithStoredColumn('restrictions', '{"v":1,"request":{"'.$field.'":null}}')[0])->toBe('request_not_allowed');
})->with(['methods', 'route_names', 'origins', 'referrers']);

it('names the required scope when the stored scopes are a JSON null literal', function (): void {
    $seed = authenticator();
    $fixture = authenticator([
        'defaultRate' => 0,
        'record' => new InMemoryApiKeyRecord(id: '42', keyPrefix: $seed['prefix'], keyHash: $seed['hash'], scopes: 'null'),
        'exceptionReporter' => function (Throwable $exception): void {},
    ]);

    try {
        $fixture['auth']->authenticate($fixture['token'], keyContext(), ScopeData::tryFromString('items:read'));
        $this->fail('expected insufficient_scope');
    } catch (ApiKeyRejectionException $rejection) {
        expect($rejection->render()->headers->get('WWW-Authenticate'))->toBe('Bearer error="insufficient_scope", scope="items:read"');
    }
});

it('passes the requested scope to the credential perimeter decision', function (): void {
    $issued = makeCodec()->issue();
    $organisationId = '0195d7a4-6bd6-7000-8000-000000000002';
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read', 'files:read'],
        organisationId: $organisationId,
        ceilingPrincipalId: '0195d7a4-6bd6-7000-8000-000000000001',
    );
    $context = new KeyContextData(ip: '203.0.113.10', organisationId: $organisationId, isPerimeterRequired: true);
    $authorizer = Mockery::mock(KeyAuthorizerContract::class);
    $authorizer->shouldReceive('authorizeActor')->andReturn(new AuthorizationDecisionData(true));
    $authorizer->shouldReceive('scopesCreatorMayGrant')->andReturn(['items:read', 'files:read']);
    $authorizer->shouldReceive('authorizeScopes')->andReturn(new AuthorizationDecisionData(true));
    $authorizer->shouldReceive('rateLimit')->andReturn([]);
    $authorizer->shouldReceive('authorizeCredentialCeiling')->twice()->andReturnUsing(
        fn (ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required): AuthorizationDecisionData => new AuthorizationDecisionData(
            $required?->value() === 'items:read' && $granted->allows($required),
        ),
    );
    ['auth' => $auth, 'token' => $token] = authenticator(['record' => $record, 'authorizer' => $authorizer]);

    expect($auth->authenticate($token, $context, ScopeData::tryFromString('items:read'))->record)->toBe($record)
        ->and(fn () => $auth->authenticate($token, $context, ScopeData::tryFromString('files:read')))
        ->toThrow(fn (ApiKeyRejectionException $exception) => expect($exception->errorCode())->toBe('request_not_allowed'));
});

it('refuses an unbound key when the product builds the context with defaults', function (bool $isHttpContext): void {
    $authorizer = Mockery::mock(KeyAuthorizerContract::class);
    $authorizer->shouldNotReceive('authorizeActor');
    $authorizer->shouldNotReceive('authorizeCredentialCeiling');
    ['auth' => $auth, 'token' => $token] = authenticator(['authorizer' => $authorizer]);

    $context = $isHttpContext
        ? KeyContextService::fromRequest(Request::create('/api/v1/items', 'GET', server: ['REMOTE_ADDR' => '203.0.113.10']))
        : new KeyContextData('203.0.113.10');

    expect(fn () => $auth->authenticate($token, $context, ScopeData::tryFromString('items:write')))
        ->toThrow(fn (ApiKeyRejectionException $exception) => expect($exception->errorCode())->toBe('invalid_token'));
})->with([true, false]);

it('uses the refusing cache window deadline and refunds only its earlier reservation', function (bool $hasRolledOver): void {
    $this->freezeTime();
    $store = new ArrayStore;
    $cache = Mockery::mock(CacheRepository::class, [$store])->makePartial();
    $limiter = new CacheAttemptLimiterService($cache);
    $limiter->charge('day', 86_400, 1);
    $cache->shouldReceive('many')->with(['day', 'day:timer'])->once()
        ->andReturnUsing(function (array $keys) use ($store, $limiter, $hasRolledOver): array {
            if ($hasRolledOver) {
                $this->travel(61)->seconds();
                $limiter->charge('minute', 60, 2);
            }

            return $store->many($keys);
        });
    ['auth' => $auth, 'token' => $token] = authenticator([
        'limiter' => $limiter,
        'authorizer' => (new FakeKeyAuthorizer)->withRateLimits([
            new RateLimitDecisionData('minute', 2, 60),
            new RateLimitDecisionData('day', 1, 86_400),
        ]),
    ]);

    expect(fn () => $auth->authenticate($token, keyContext()))->toThrow(function (ApiKeyRejectionException $exception) use ($hasRolledOver): void {
        expect($exception->getStatusCode())->toBe(429)
            ->and($exception->render()->headers->get('Retry-After'))->toBe($hasRolledOver ? '86339' : '86400');
    });
    expect($cache->get('minute'))->toBe($hasRolledOver ? 1 : 0)
        ->and($cache->get('day'))->toBe(1);
})->with([false, true]);

it('reports a quota refund failure and keeps the selected refusal', function (): void {
    $limiter = Mockery::mock(AttemptLimiterContract::class);
    $limiter->expects('hit')->with('minute', 60)->andReturn(2);
    $limiter->expects('availableIn')->with('minute')->andReturn(31);
    $failure = new RuntimeException('Cache refund failed.');
    $limiter->expects('decrement')->with('minute')->andThrow($failure);
    $reported = [];
    ['auth' => $auth, 'token' => $token] = authenticator([
        'limiter' => $limiter,
        'authorizer' => (new FakeKeyAuthorizer)->withRateLimits([new RateLimitDecisionData('minute', 1, 60)]),
        'exceptionReporter' => function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        },
    ]);

    expect(fn () => $auth->authenticate($token, keyContext()))->toThrow(function (ApiKeyRejectionException $exception): void {
        expect($exception->getStatusCode())->toBe(429);
    });
    expect($reported)->toBe([$failure]);
});
