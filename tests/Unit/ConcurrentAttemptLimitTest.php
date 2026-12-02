<?php

declare(strict_types=1);

use Qiick\ApiKeys\ApiKeyAuthenticator;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\FailedAttemptLimiter;
use Qiick\ApiKeys\IpAllowlist;
use Qiick\ApiKeys\KeyContext;
use Qiick\ApiKeys\RateLimitDecision;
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
use Qiick\ApiKeys\TokenCodec;
use Qiick\ApiKeys\UsageRecorder;

mutates(ApiKeyAuthenticator::class);
mutates(FailedAttemptLimiter::class);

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

function concurrentCodec(): TokenCodec
{
    return new TokenCodec(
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
    $authenticator = new ApiKeyAuthenticator(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlist,
        usageRecorder: new UsageRecorder,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $limiter,
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContext('203.0.113.10', isPerimeterRequired: false));

    $secondOutcome = null;
    $limiter->interleave(function () use (&$secondOutcome, $authenticate): void {
        $secondOutcome = concurrentOutcome($authenticate);
    });
    $firstOutcome = concurrentOutcome($authenticate);

    expect([$firstOutcome, $secondOutcome])->toEqualCanonicalizing(['authenticated', 'too_many_requests'])
        ->and($limiter->inner->hitsFor('api-keys:v1:key:42'))->toBe(1);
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
    $authenticator = new ApiKeyAuthenticator(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlist,
        usageRecorder: new UsageRecorder,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiter($failureLimiter, maxPerMinute: 1),
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContext('203.0.113.10', isPerimeterRequired: false));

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
    $authenticator = new ApiKeyAuthenticator(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlist,
        usageRecorder: new UsageRecorder,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiter($failures, maxPerMinute: 1),
        defaultRateLimitPerMinute: 0,
    );
    $authenticate = fn () => $authenticator->authenticate($issued->plainText, new KeyContext('203.0.113.10', isPerimeterRequired: false));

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
    $authenticator = new ApiKeyAuthenticator(
        codec: $codec,
        repository: $repository,
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlist,
        usageRecorder: new UsageRecorder,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: new FakeAttemptLimiter,
        failedAttemptLimiter: new FailedAttemptLimiter(new FakeAttemptLimiter, maxPerMinute: 1),
    );
    $context = new KeyContext('203.0.113.10', isPerimeterRequired: $isPerimeterRequired);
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
            if (str_ends_with($key, RateLimitDecision::DAY_BUCKET_SUFFIX)) {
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
    $authenticator = new ApiKeyAuthenticator(
        codec: $codec,
        repository: new FakeApiKeyRepository([$record]),
        authorizer: new FakeKeyAuthorizer,
        vocabulary: new ArrayScopeVocabulary(['items:read']),
        ipAllowlist: new IpAllowlist,
        usageRecorder: new UsageRecorder,
        clock: new FixedClock(new DateTimeImmutable('2026-01-15 12:00:00')),
        attemptLimiter: $failingOnDayWindow,
        exceptionReporter: static function (Throwable $exception): void {},
    );

    expect(concurrentOutcome(fn () => $authenticator->authenticate($issued->plainText, new KeyContext('203.0.113.10', isPerimeterRequired: false))))
        ->toBe('service_unavailable')
        ->and($counter->hitsFor(RateLimitDecision::API_KEY_BUCKET_PREFIX.'42'))->toBe(0);
});
