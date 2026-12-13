<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\RateLimitDecisionData;
use Qiick\ApiKeys\ResourceRestrictionsData;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;

/**
 * @api Configurable {@see KeyAuthorizerContract} for tests.
 *
 * Fail-closed for ownerless and creator-less keys unless the test sets an
 * explicit ceiling (the product decides the ceiling; the fake stays safe by default).
 */
final class FakeKeyAuthorizer implements KeyAuthorizerContract
{
    use EnsuresTestingEnvironmentTrait;

    /**
     * @param  list<string>  $creatorMayGrant
     * @param  array<string|int, list<string>>  $creatorMayGrantById
     * @param  list<RateLimitDecisionData>  $rateLimits
     */
    public function __construct(
        private AuthorizationDecisionData $actor = new AuthorizationDecisionData(true),
        private AuthorizationDecisionData $scopes = new AuthorizationDecisionData(true),
        private AuthorizationDecisionData $resources = new AuthorizationDecisionData(true),
        private array $rateLimits = [],
        private array $creatorMayGrant = [],
        private array $creatorMayGrantById = [],
        private bool $allowOwnerlessCeiling = false,
        private AuthorizationDecisionData $credentialCeiling = new AuthorizationDecisionData(false),
    ) {
        self::ensureTestingEnvironment();
    }

    public function authorizeActor(ApiKeyRecordContract $record, KeyContextData $context): AuthorizationDecisionData
    {
        return $this->actor;
    }

    public function authorizeScopes(
        ApiKeyRecordContract $record,
        ScopeSetData $granted,
        ?ScopeData $required,
        KeyContextData $context,
    ): AuthorizationDecisionData {
        return $this->scopes;
    }

    public function authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return $this->credentialCeiling;
    }

    public function scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContextData $context): array
    {
        $ceilingId = $record->ownerIdentifier() ?? $record->createdByIdentifier();

        if ($this->creatorMayGrantById !== [] && $ceilingId !== null && array_key_exists($ceilingId, $this->creatorMayGrantById)) {
            return $this->creatorMayGrantById[$ceilingId];
        }

        if ($this->creatorMayGrant !== []) {
            return $this->creatorMayGrant;
        }

        if ($ceilingId === null && ! $this->allowOwnerlessCeiling) {
            return [];
        }

        return $knownScopes;
    }

    public function rateLimit(ApiKeyRecordContract $record, KeyContextData $context): array
    {
        return $this->rateLimits;
    }

    public function authorizeResources(
        ApiKeyRecordContract $record,
        ResourceRestrictionsData $resources,
        KeyContextData $context,
    ): AuthorizationDecisionData {
        return $this->resources;
    }

    public function denyActor(string $message = 'The API key owner is no longer active.'): self
    {
        $clone = clone $this;
        $clone->actor = AuthorizationDecisionData::deny($message);

        return $clone;
    }

    public function denyScopes(): self
    {
        $clone = clone $this;
        $clone->scopes = AuthorizationDecisionData::deny('ceiling');

        return $clone;
    }

    public function denyResources(): self
    {
        $clone = clone $this;
        $clone->resources = AuthorizationDecisionData::deny('resources');

        return $clone;
    }

    /**
     * @param  list<RateLimitDecisionData>  $rateLimits
     */
    public function withRateLimits(array $rateLimits): self
    {
        $clone = clone $this;
        $clone->rateLimits = $rateLimits;

        return $clone;
    }

    /**
     * @param  list<string>  $creatorMayGrant
     */
    public function withCreatorMayGrant(array $creatorMayGrant): self
    {
        $clone = clone $this;
        $clone->creatorMayGrant = $creatorMayGrant;

        return $clone;
    }

    /**
     * @param  array<string|int, list<string>>  $creatorMayGrantById
     */
    public function withCreatorMayGrantById(array $creatorMayGrantById): self
    {
        $clone = clone $this;
        $clone->creatorMayGrantById = $creatorMayGrantById;

        return $clone;
    }

    public function allowingOwnerlessCeiling(bool $allow = true): self
    {
        $clone = clone $this;
        $clone->allowOwnerlessCeiling = $allow;

        return $clone;
    }
}
