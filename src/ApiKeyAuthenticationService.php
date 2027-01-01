<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\Contracts\UsageSideEffectContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\Enums\TokenMatchEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;

/**
 * @api Verifies a presented API key in the fixed evaluation order.
 *
 * No HTTP middleware ships with this package — products call this from their own.
 *
 * Order: failed-attempt guard → format → lookup → IP → hash_equals (dummy on miss) →
 * refuse oauth_grant → revoked/expired → unknown version/algorithm → boundary → actor →
 * request restrictions → scopes + owner ceiling → credential perimeter → resource restrictions →
 * rate limits (minute/day/month) → usage.
 *
 * Never puts `$presentedToken` in exception messages.
 */
final class ApiKeyAuthenticationService
{
    private const int USER_AGENT_MAX_LENGTH = 512;

    /** Attempts per minute for a key whose row and authorizer set no limit. */
    public const int DEFAULT_RATE_LIMIT_PER_MINUTE = 60; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /**
     * @param  (callable(\Throwable): void)|null  $exceptionReporter
     */
    public function __construct(
        private TokenCodecService $codec,
        private ApiKeyRepositoryContract $repository,
        private KeyAuthorizerContract $authorizer,
        private ScopeVocabularyContract $vocabulary,
        private IpAllowlistService $ipAllowlist,
        private ApiKeyUsageService $usageRecorder,
        private ClockContract $clock,
        private AttemptLimiterContract $attemptLimiter,
        private ?FailedAttemptLimiterService $failedAttemptLimiter = null,
        private ?UsageSideEffectContract $usageSideEffect = null,
        private int $usageThrottleSeconds = ApiKeyUsageService::DEFAULT_THROTTLE_SECONDS,
        private bool $bypassThrottleOnIpChange = true,
        private int $defaultRateLimitPerMinute = self::DEFAULT_RATE_LIMIT_PER_MINUTE,
        private mixed $exceptionReporter = null,
    ) {}

    /**
     * The failed-attempt limiter counts only failed guesses, after they fail, so
     * valid requests in flight never take a slot. Once a client's bucket is
     * full, every outcome that would tell a guess apart is answered
     * `rate_limited` instead: a guess over the limit, and a correct key (see
     * {@see verify()}). Racing guesses therefore reveal at most
     * `maxPerMinute` outcomes per window.
     *
     * @throws ApiKeyRejectionException
     */
    public function authenticate(
        #[\SensitiveParameter] string $presentedToken,
        KeyContextData $context,
        ?ScopeData $requiredScope = null,
    ): AuthenticationResultData {
        $clientIp = $context->ip;

        $this->refuseWhileFailedAttemptsBlock($clientIp);

        try {
            return $this->verify($presentedToken, $context, $requiredScope);
        } catch (ApiKeyRejectionException $rejection) {
            $failedAttemptLimiter = $this->failedAttemptLimiter;

            if ($rejection->shouldCountAsFailedGuess() && $failedAttemptLimiter !== null && ! $this->onAttemptStore(fn (): bool => $failedAttemptLimiter->countFailure($clientIp))) {
                throw $this->failedAttemptsExceeded($failedAttemptLimiter, $clientIp);
            }

            throw $rejection;
        }
    }

    /**
     * The evaluation order itself, one step per call. The failed-attempt
     * limiter counts unusable tokens, including an empty token passed by the
     * HTTP adapter. A matched token with an invalid binding keeps its 401
     * response without consuming attempts.
     *
     * @throws ApiKeyRejectionException
     */
    private function verify(
        #[\SensitiveParameter] string $presentedToken,
        KeyContextData $context,
        ?ScopeData $requiredScope,
    ): AuthenticationResultData {
        if ($presentedToken === '') {
            throw ApiKeyRejectionException::missingToken();
        }

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        [$matched, $matchKind] = $this->findMatchingCandidate($presentedToken, $context->ip, $now);
        $this->assertCredentialUsable($matched, $context, $now);

        // The credential is valid. If racing guesses filled the bucket meanwhile, do not reveal it.
        $this->refuseWhileFailedAttemptsBlock($context->ip);

        $restrictions = $this->assertRequestAllowed($matched, $context);
        $granted = $this->resolveGrantedScopes($matched, $context, $requiredScope);

        if ($matched->ceilingPrincipalId() !== null && ! $this->authorizer->authorizeCredentialCeiling($matched, $granted, $requiredScope, $context)->allowed) {
            throw ApiKeyRejectionException::requestNotAllowed();
        }

        $this->assertResourcesAllowed($matched, $restrictions->resources, $context);
        $this->enforceRateLimits($matched, $context);
        $this->recordUsageWhenDue($matched, $context, $now);

        $legacyMatcher = $this->codec->legacyMatcherFor($presentedToken, $now);

        return new AuthenticationResultData(
            $matched,
            $granted,
            $matchKind === TokenMatchEnum::Previous,
            $legacyMatcher === null ? null : $legacyMatcher::class,
        );
    }

    /**
     * @throws ApiKeyRejectionException when the client's failed-attempt bucket is full
     */
    private function refuseWhileFailedAttemptsBlock(?string $clientIp): void
    {
        $failedAttemptLimiter = $this->failedAttemptLimiter;

        if ($failedAttemptLimiter !== null && $this->onAttemptStore(fn (): bool => $failedAttemptLimiter->isBlocked($clientIp))) {
            throw $this->failedAttemptsExceeded($failedAttemptLimiter, $clientIp);
        }
    }

    /**
     * The row whose current or previous secret matches, after filtering by IP.
     * A prefix with no usable candidates still spends a dummy comparison and
     * shares the failure response and budget with a wrong secret.
     *
     * @return array{ApiKeyRecordContract, TokenMatchEnum}
     *
     * @throws ApiKeyRejectionException
     */
    private function findMatchingCandidate(#[\SensitiveParameter] string $presentedToken, ?string $clientIp, \DateTimeImmutable $now): array
    {
        // Pass $now so a legacy matcher past its accept_until no longer recognises the token.
        $keyPrefix = $this->codec->prefixOf($presentedToken, $now);

        if ($keyPrefix === null) {
            throw ApiKeyRejectionException::invalidToken();
        }

        // Repository failures are infrastructure errors, not failed guesses: authenticate() releases the limiter slot.
        $candidates = [];

        foreach ($this->repository->findCandidatesByPrefix($keyPrefix) as $candidate) {
            if ($this->allowsClientIp($candidate, $clientIp)) {
                $candidates[] = $candidate;
            }
        }

        if ($candidates === []) {
            $this->codec->performDummyMatch($presentedToken);

            throw ApiKeyRejectionException::invalidToken();
        }

        foreach ($candidates as $candidate) {
            $matchKind = $this->codec->match(
                $presentedToken,
                $candidate->keyHash(),
                $candidate->previousKeyHash(),
                $candidate->previousKeyValidUntil(),
                $now,
                $candidate->hashAlgorithm(),
            );

            if ($matchKind !== TokenMatchEnum::None) {
                return [$candidate, $matchKind];
            }
        }

        throw ApiKeyRejectionException::invalidToken();
    }

    /** A malformed allowlist excludes this candidate while retaining the stored-data diagnostic. */
    private function allowsClientIp(#[\SensitiveParameter] ApiKeyRecordContract $candidate, ?string $clientIp): bool
    {
        try {
            $allowlist = $this->decodedStoredJson($candidate, 'ip_allowlist', $candidate->rawIpAllowlist(), ApiKeyRejectionException::invalidToken(...), isList: true);
        } catch (ApiKeyRejectionException) {
            return false;
        }

        return $this->ipAllowlist->allows($clientIp, $allowlist);
    }

    /**
     * Kind, revocation, exposure, expiry, token version and actor. An unknown
     * hash_algorithm is refused inside TokenCodecService::match(), in one place.
     *
     * @throws ApiKeyRejectionException
     */
    private function assertCredentialUsable(#[\SensitiveParameter] ApiKeyRecordContract $matched, KeyContextData $context, \DateTimeImmutable $now): void
    {
        // An oauth_grant row stands for an OAuth grant: it has no bearer secret a client may present.
        if ($matched->credentialKind() === CredentialKindEnum::OauthGrant) {
            throw ApiKeyRejectionException::invalidToken();
        }

        if ($matched->revokedAt() !== null) {
            throw ApiKeyRejectionException::invalidToken('The API key has been revoked.');
        }

        if ($matched->exposedAt() !== null) {
            throw ApiKeyRejectionException::invalidToken();
        }

        if ($matched->expiresAt() !== null && $now >= $matched->expiresAt()) {
            throw ApiKeyRejectionException::invalidToken('The API key has expired.');
        }

        if (! in_array($matched->tokenVersion(), TokenCodecService::SUPPORTED_TOKEN_VERSIONS, true)) {
            throw ApiKeyRejectionException::invalidToken();
        }

        if (! $this->hasUsableCredentialBinding($matched, $context)) {
            // A concurrent guess can fill the bucket after the first check.
            $this->refuseWhileFailedAttemptsBlock($context->ip);

            throw ApiKeyRejectionException::invalidCredentialBinding();
        }

        $actor = $this->authorizer->authorizeActor($matched, $context);

        if (! $actor->allowed) {
            throw ApiKeyRejectionException::invalidToken(
                $actor->denialMessage ?? 'The API key is not valid.',
            );
        }
    }

    /**
     * Returns the parsed request restrictions, whose resource part is checked
     * once the scopes are known.
     *
     * @throws ApiKeyRejectionException
     */
    private function assertRequestAllowed(#[\SensitiveParameter] ApiKeyRecordContract $matched, KeyContextData $context): KeyRestrictionsData
    {
        $restrictions = KeyRestrictionsData::parse(
            $this->decodedStoredJson($matched, 'restrictions', $matched->rawRestrictions(), ApiKeyRejectionException::requestNotAllowed(...), isList: false),
        );

        if ($restrictions->isDenied) {
            throw ApiKeyRejectionException::requestNotAllowed();
        }

        if (! (new RequestRestrictionsService)->allows($restrictions->request, $context)) {
            throw ApiKeyRejectionException::requestNotAllowed();
        }

        return $restrictions;
    }

    /**
     * The stored scopes, narrowed to the owner's ceiling, checked against the
     * required scope and then by the product's authorizer.
     *
     * @throws ApiKeyRejectionException
     */
    private function resolveGrantedScopes(#[\SensitiveParameter] ApiKeyRecordContract $matched, KeyContextData $context, ?ScopeData $requiredScope): ScopeSetData
    {
        $storedScopes = ScopeSetData::parseStoredExpanded(
            $this->decodedStoredJson($matched, 'scopes', $matched->rawScopes(), fn (): ApiKeyRejectionException => ApiKeyRejectionException::noUsableScopes($requiredScope?->value()), isList: true),
            $this->vocabulary,
        );

        if ($storedScopes->isEmpty()) {
            throw ApiKeyRejectionException::noUsableScopes($requiredScope?->value());
        }

        $granted = $this->narrowToOwnerCeiling($matched, $storedScopes, $context);

        if ($granted->isEmpty()) {
            throw ApiKeyRejectionException::noUsableScopes($requiredScope?->value());
        }

        if ($requiredScope !== null && ! $granted->allows($requiredScope)) {
            throw ApiKeyRejectionException::insufficientScope($requiredScope->value());
        }

        $scopeDecision = $this->authorizer->authorizeScopes(
            $matched,
            $granted,
            $requiredScope,
            $context,
        );

        if (! $scopeDecision->allowed) {
            if ($requiredScope !== null) {
                throw ApiKeyRejectionException::insufficientScope($requiredScope->value());
            }

            throw ApiKeyRejectionException::noUsableScopes();
        }

        return $granted;
    }

    /**
     * Only installation routes outside the Access perimeter can use an
     * unbound key. Verify the stored binding before the product authorizer
     * can use it in queries.
     */
    private function hasUsableCredentialBinding(#[\SensitiveParameter] ApiKeyRecordContract $record, KeyContextData $context): bool
    {
        $organisationId = $record->organisationId();
        $ceilingPrincipalId = $record->ceilingPrincipalId();

        if ($organisationId !== $context->organisationId || ($organisationId !== null && (! Str::isUuid($organisationId) || strtolower($organisationId) !== $organisationId))) {
            return false;
        }

        if ($ceilingPrincipalId === null) {
            return ! $context->isPerimeterRequired && $organisationId === null;
        }

        return Str::isUuid($ceilingPrincipalId) && strtolower($ceilingPrincipalId) === $ceilingPrincipalId;
    }

    /**
     * @throws ApiKeyRejectionException
     */
    private function assertResourcesAllowed(#[\SensitiveParameter] ApiKeyRecordContract $matched, ResourceRestrictionsData $resources, KeyContextData $context): void
    {
        if ($resources->isEmpty()) {
            return;
        }

        $resourceDecision = $this->authorizer->authorizeResources(
            $matched,
            $resources,
            $context,
        );

        if (! $resourceDecision->allowed) {
            throw ApiKeyRejectionException::requestNotAllowed();
        }
    }

    private function recordUsageWhenDue(#[\SensitiveParameter] ApiKeyRecordContract $matched, KeyContextData $context, \DateTimeImmutable $now): void
    {
        $wasFirstUse = $matched->lastUsedAt() === null;

        if ($this->usageRecorder->shouldRecord(
            $now,
            $matched->lastUsedAt(),
            $matched->lastUsedIp(),
            $context->ip,
            $this->usageThrottleSeconds,
            $this->bypassThrottleOnIpChange,
        )) {
            $this->recordUsageQuietly($matched, $context->ip, $context->userAgent, $now, $wasFirstUse);
        }
    }

    /**
     * Runs a call on the attempt store (Redis, Memcached). A store that is down
     * fails closed as a typed 503, never a bare 500: the cause is reported, the
     * client gets a stable `service_unavailable` it can retry.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $call
     * @return TResult
     *
     * @throws ApiKeyRejectionException
     */
    private function onAttemptStore(callable $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $exception) {
            $this->reportException($exception);

            throw ApiKeyRejectionException::serviceUnavailable();
        }
    }

    private function failedAttemptsExceeded(FailedAttemptLimiterService $failedAttemptLimiter, ?string $clientIp): ApiKeyRejectionException
    {
        return ApiKeyRejectionException::rateLimited(
            $this->onAttemptStore(fn (): int => $failedAttemptLimiter->availableIn($clientIp)),
            $failedAttemptLimiter->maxPerMinute(),
            remaining: 0,
        );
    }

    /**
     * The product decides the ceiling, also for keys with no owner or creator:
     * the package cannot know who may grant what. Narrow against the expanded
     * offer (writes imply reads) before collapsing.
     */
    private function narrowToOwnerCeiling(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        ScopeSetData $storedScopes,
        KeyContextData $context,
    ): ScopeSetData {
        $allowedValues = $this->authorizer->scopesCreatorMayGrant(
            $record,
            $storedScopes->valuesOfferedToAuthorizer(),
            $context,
        );

        return $storedScopes->narrowedTo($allowedValues)->collapsed();
    }

    private function recordUsageQuietly(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        ?string $ip,
        ?string $userAgent,
        \DateTimeImmutable $usedAt,
        bool $wasFirstUse,
    ): void {
        $userAgent = $this->userAgentForStorage($userAgent);

        try {
            $this->repository->recordUsage($record, $ip, $userAgent, $usedAt);

            if ($this->usageSideEffect !== null) {
                $this->usageSideEffect->afterRecorded($record, $ip, $userAgent, $wasFirstUse && $this->winsFirstUse($record));
            }
        } catch (\Throwable $exception) {
            $this->reportException($exception);
        }
    }

    /**
     * Requests that race on a new key all read it as never used. The atomic
     * counter lets one of them report the first use.
     */
    private function winsFirstUse(#[\SensitiveParameter] ApiKeyRecordContract $record): bool
    {
        $bucket = RateLimitDecisionData::API_KEY_BUCKET_PREFIX.$record->publicId().RateLimitDecisionData::FIRST_USE_BUCKET_SUFFIX;

        return $this->attemptLimiter->hit($bucket, RateLimitDecisionData::DAY_WINDOW_SECONDS) === 1;
    }

    /**
     * PostgreSQL text rejects invalid UTF-8 and NUL. Keep the usage write
     * when the client supplies a header that the database cannot store.
     */
    private function userAgentForStorage(?string $userAgent): ?string
    {
        if ($userAgent === null || ! mb_check_encoding($userAgent, 'UTF-8') || str_contains($userAgent, "\0")) {
            return null;
        }

        return mb_substr($userAgent, 0, self::USER_AGENT_MAX_LENGTH, 'UTF-8');
    }

    /**
     * Products pass the JSON columns as stored ({@see ApiKeyRecordContract::rawIpAllowlist()}
     * and its siblings). Laravel's `array` cast would read JSON that does not
     * decode as null, which means "no restriction" for the allowlist and the
     * restrictions. A string is decoded here instead; one that does not decode
     * (an empty string included) denies the key and is reported, so a corrupted
     * row never authenticates without its limits.
     *
     * Decoding to arrays loses the difference between a JSON object and a list:
     * `{}` would become `[]`, an open allowlist. So the shape is checked on the
     * object decode first, and a column that must be a list but holds anything
     * else is denied and reported the same way. The value is returned as that
     * object decode: `restrictions` is an object, and
     * {@see KeyRestrictionsData::parse()} checks its shape at every depth.
     *
     * @param  callable(): ApiKeyRejectionException  $denial
     *
     * @throws ApiKeyRejectionException when the stored string is not valid JSON, or not a list where one is required
     */
    private function decodedStoredJson(#[\SensitiveParameter] ApiKeyRecordContract $record, string $column, mixed $stored, callable $denial, bool $isList): mixed
    {
        if (! is_string($stored)) {
            return $stored;
        }

        try {
            $shape = json_decode($stored, false, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->reportException(new \UnexpectedValueException(
                "The stored {$column} of API key {$record->publicId()} is not valid JSON: the key is denied.",
                previous: $exception,
            ));

            throw $denial();
        }

        // Only SQL NULL (a PHP null from the record) means "not set": a stored JSON null is a
        // value someone wrote, and reading it as "no restriction" would fail open.
        if ($shape === null) {
            $this->reportException(new \UnexpectedValueException(
                "The stored {$column} of API key {$record->publicId()} is JSON null; only SQL NULL means no restriction: the key is denied.",
            ));

            throw $denial();
        }

        // A JSON list decodes to a PHP array, an object to stdClass.
        if ($isList && ! is_array($shape)) {
            $this->reportException(new \UnexpectedValueException(
                "The stored {$column} of API key {$record->publicId()} is not a JSON list: the key is denied.",
            ));

            throw $denial();
        }

        // The tree as decoded: `scopes` and `ip_allowlist` are lists of strings either way, and
        // KeyRestrictionsData needs objects kept apart from lists at every depth.
        return $shape;
    }

    private function reportException(\Throwable $exception): void
    {
        if (is_callable($this->exceptionReporter)) {
            ($this->exceptionReporter)($exception);

            return;
        }

        // Laravel helper when present; host apps without it still authenticate.
        if (\function_exists('report')) {
            report($exception);
        }
    }

    /**
     * @throws ApiKeyRejectionException
     */
    private function enforceRateLimits(#[\SensitiveParameter] ApiKeyRecordContract $record, KeyContextData $context): void
    {
        $minute = $record->rateLimitPerMinute();
        $day = $record->rateLimitPerDay();
        $month = $record->rateLimitPerMonth();

        if (min($minute ?? 1, $day ?? 1, $month ?? 1) < 1) {
            throw ApiKeyRejectionException::requestNotAllowed();
        }

        $decisions = $this->authorizer->rateLimit($record, $context);

        if ($decisions === []) {
            $decisions = $this->defaultRateLimits($record->publicId(), $minute, $day, $month);
        }

        $chargedWindows = [];
        $limiter = $this->attemptLimiter;

        foreach ($decisions as $decision) {
            $maxAttempts = $decision->maxAttempts;

            if ($maxAttempts === null) {
                continue;
            }

            // Count first, then compare: one atomic step, so concurrent requests cannot all see room.
            try {
                $window = $this->onAttemptStore(fn (): array => $limiter instanceof CacheAttemptLimiterService
                    ? $limiter->charge($decision->bucketKey, $decision->decaySeconds, $maxAttempts)
                    : ['count' => $limiter->hit($decision->bucketKey, $decision->decaySeconds), 'deadline' => 0, 'retryAfter' => null]);
            } catch (ApiKeyRejectionException $storeFailure) {
                // The request is refused as 503, so the windows already counted take it back.
                $this->refundQuietly($chargedWindows);

                throw $storeFailure;
            }

            if ($window['count'] > $maxAttempts) {
                if (! $limiter instanceof CacheAttemptLimiterService) {
                    $chargedWindows[] = [$decision->bucketKey, 0];
                }

                $this->refundQuietly($chargedWindows);
                $retryAfter = $window['retryAfter'] ?? $this->onAttemptStore(fn (): int => $limiter->availableIn($decision->bucketKey));

                throw ApiKeyRejectionException::rateLimited(
                    $retryAfter,
                    $maxAttempts,
                    remaining: 0,
                    resetAfterSeconds: $retryAfter,
                );
            }

            $chargedWindows[] = [$decision->bucketKey, $window['deadline']];
        }
    }

    /**
     * Takes one attempt back from each bucket. A store that fails here is
     * reported, never thrown: the caller is already refusing the request.
     *
     * @param  list<array{string, int}>  $chargedWindows
     */
    private function refundQuietly(array $chargedWindows): void
    {
        foreach ($chargedWindows as [$bucketKey, $deadline]) {
            try {
                if ($this->attemptLimiter instanceof CacheAttemptLimiterService) {
                    $this->attemptLimiter->refund($bucketKey, $deadline);
                } else {
                    $this->attemptLimiter->decrement($bucketKey);
                }
            } catch (\Throwable $exception) {
                $this->reportException($exception);
            }
        }
    }

    /**
     * Validated row limits, with the package default for a missing minute limit.
     *
     * @return list<RateLimitDecisionData>
     */
    private function defaultRateLimits(string $publicId, ?int $minute, ?int $day, ?int $month): array
    {
        $bucket = RateLimitDecisionData::API_KEY_BUCKET_PREFIX.$publicId;
        $decisions = [new RateLimitDecisionData(
            bucketKey: $bucket,
            maxAttempts: $minute ?? ($this->defaultRateLimitPerMinute === 0 ? null : $this->defaultRateLimitPerMinute),
            decaySeconds: RateLimitDecisionData::MINUTE_WINDOW_SECONDS,
        )];

        if ($day !== null) {
            $decisions[] = new RateLimitDecisionData(
                bucketKey: $bucket.RateLimitDecisionData::DAY_BUCKET_SUFFIX,
                maxAttempts: $day,
                decaySeconds: RateLimitDecisionData::DAY_WINDOW_SECONDS,
            );
        }

        if ($month !== null) {
            $decisions[] = new RateLimitDecisionData(
                bucketKey: $bucket.RateLimitDecisionData::MONTH_BUCKET_SUFFIX,
                maxAttempts: $month,
                decaySeconds: RateLimitDecisionData::MONTH_WINDOW_SECONDS,
            );
        }

        return $decisions;
    }
}
