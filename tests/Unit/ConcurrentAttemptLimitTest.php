<?php

declare(strict_types=1);

use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\RateLimitDecisionData;
use Qiick\ApiKeys\Testing\ArrayScopeVocabulary;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeAttemptLimiter;
use Qiick\ApiKeys\Testing\FakeKeyAuthorizer;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Testing\FixedEnvironment;
use Qiick\ApiKeys\Testing\FixedRandomSource;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\Tests\Support\InterleavingAttemptLimiter;
use Qiick\ApiKeys\Tests\Support\ReentrantApiKeyRepository;
use Qiick\ApiKeys\TokenCodecService;

mutates(ApiKeyAuthenticationService::class);
mutates(FailedAttemptLimiterService::class);

/**
 * Runs `$authenticate` and reports its outcome as a short label, so two
 * interleaved requests can be compared without nested try/catch blocks.
 */
function concurrentOutcome(Closure $authenticate): string
{
    try {
        $authenticate();

        return 'authenticated';
    } catch (ApiKeyRejectionException $rejection) {
        return $rejection->errorCode();
    }
}

function concurrentCodec(): TokenCodecService
{
    return new TokenCodecService(
        productPrefix: 'tst',
        environment: new FixedEnvironment(TokenEnvironmentEnum::Test),
        random: new FixedRandomSource('concurrency-seed-for-deterministic-tests!'),
    );
}

it('admits only maxAttempts requests when two requests race on one key bucket', function (): void {
    $codec = concurrentCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
        rateLimitPerMinute: 1,
    );
    $limiter = new InterleavingAttemptLimiter;
    $authenticator = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $limiter,
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    $secondOutcome = null;
    $limiter->interleave(function () use (&$secondOutcome, $authenticate): void {
        $secondOutcome = concurrentOutcome($authenticate);
    });
    $firstOutcome = concurrentOutcome($authenticate);

    expect([$firstOutcome, $secondOutcome])->toEqualCanonicalizing(['authenticated', 'too_many_requests'])
        ->and($limiter->inner->hitsFor('api-keys:v1:key:00000000-0000-7000-8000-000000000001'))->toBe(1);
});

it('evaluates only maxPerMinute guesses when two invalid guesses race from one IP', function (): void {
    $codec = concurrentCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: hash('sha256', 'a different secret'),
        scopes: ['items:read'],
    );
    $failureLimiter = new InterleavingAttemptLimiter;
    $authenticator = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiterService($failureLimiter, maxPerMinute: 1),
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    $secondOutcome = null;
    $failureLimiter->interleave(function () use (&$secondOutcome, $authenticate): void {
        $secondOutcome = concurrentOutcome($authenticate);
    });
    $firstOutcome = concurrentOutcome($authenticate);

    expect([$firstOutcome, $secondOutcome])->toEqualCanonicalizing(['invalid_token', 'too_many_requests'])
        ->and($failureLimiter->inner->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(1);
});

it('never refuses a valid key because other valid requests from its IP are still being verified', function (): void {
    $codec = concurrentCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    );
    $repository = new ReentrantApiKeyRepository(new FakeApiKeyRepository([$record]));
    $failures = new FakeAttemptLimiter;
    $authenticator = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiterService($failures, maxPerMinute: 1),
        defaultRateLimitPerMinute: 0,
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContextData('203.0.113.10', isPerimeterRequired: false));

    $secondOutcome = null;
    $repository->interleave(function () use (&$secondOutcome, $authenticate): void {
        $secondOutcome = concurrentOutcome($authenticate);
    });
    $firstOutcome = concurrentOutcome($authenticate);

    expect([$firstOutcome, $secondOutcome])->toBe(['authenticated', 'authenticated'])
        ->and($failures->hitsFor('api-keys:v1:failures:v4:203.0.113.10'))->toBe(0);
});

it('answers a matched key rate_limited when racing guesses fill its IP bucket while it is verified', function (bool $isPerimeterRequired): void {
    $codec = concurrentCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
    );
    $repository = new ReentrantApiKeyRepository(new FakeApiKeyRepository([$record]));
    $authenticator = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiterService(new FakeAttemptLimiter, maxPerMinute: 1),
    );
    $context = new KeyContextData('203.0.113.10', isPerimeterRequired: $isPerimeterRequired);
    $wrongGuess = $codec->issue()->plainText;

    // The guess runs inside the correct key's lookup and fills the bucket before its outcome is known.
    $guessOutcome = null;
    $repository->interleave(function () use (&$guessOutcome, $authenticator, $wrongGuess, $context): void {
        $guessOutcome = concurrentOutcome(fn () => $authenticator->authenticate($wrongGuess, $context));
    });
    $keyOutcome = concurrentOutcome(fn () => $authenticator->authenticate($issued->plainText, $context));

    expect($guessOutcome)->toBe('invalid_token')
        ->and($keyOutcome)->toBe('too_many_requests');
})->with([true, false]);

it('takes back the windows already counted when the store fails on a later one', function (): void {
    $codec = concurrentCodec();
    $issued = $codec->issue();
    $record = new InMemoryApiKeyRecord(
        id: '42',
        keyPrefix: $issued->keyPrefix,
        keyHash: $issued->keyHash,
        scopes: ['items:read'],
        rateLimitPerMinute: 5,
        rateLimitPerDay: 5,
    );
    $counter = new FakeAttemptLimiter;
    // Counts the minute window, then fails on the day window, like a store that drops mid-request.
    $failingOnDayWindow = new class($counter) implements AttemptLimiterContract
    {
        public function __construct(private FakeAttemptLimiter $counter) {}

        public function hit(string $key, int $decaySeconds = 60): int
        {
            if (str_ends_with($key, RateLimitDecisionData::DAY_BUCKET_SUFFIX)) {
                throw new RuntimeException('store down');
            }

            return $this->counter->hit($key, $decaySeconds);
        }

        public function decrement(string $key): void
        {
            $this->counter->decrement($key);
        }

        public function availableIn(string $key): int
        {
            return $this->counter->availableIn($key);
        }

        public function remaining(string $key, int $maxAttempts): int
        {
            return $this->counter->remaining($key, $maxAttempts);
        }
    };
    $authenticator = new ApiKeyAuthenticationService(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlistService,
        usageRecorder: new ApiKeyUsageService,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $failingOnDayWindow,
        exceptionReporter: static function (Throwable $exception): void {},
    );

    expect(concurrentOutcome(fn () => $authenticator->authenticate($issued->plainText, new KeyContextData('203.0.113.10', isPerimeterRequired: false))))
        ->toBe('service_unavailable')
        ->and($counter->hitsFor(RateLimitDecisionData::API_KEY_BUCKET_PREFIX.'00000000-0000-7000-8000-000000000001'))->toBe(0);
});
