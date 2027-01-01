<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;

/**
 * @api Successful authentication outcome.
 *
 * When `$legacyMatcherClass` is non-null the presented token matched a legacy
 * matcher — products should dispatch {@see Events\ApiKeyLegacyTokenUsedEvent} only then
 * (never on format/hash miss).
 */
final readonly class AuthenticationResultData implements \JsonSerializable
{
    /**
     * @param  class-string|null  $legacyMatcherClass
     */
    public function __construct(
        #[\SensitiveParameter] public ApiKeyRecordContract $record,
        public ScopeSetData $grantedScopes,
        public bool $usedPreviousSecret,
        public ?string $legacyMatcherClass = null,
    ) {}

    /** @return array{grantedScopes: ScopeSetData, usedPreviousSecret: bool, legacyMatcherClass: class-string|null} */
    public function __debugInfo(): array
    {
        return [
            'grantedScopes' => $this->grantedScopes,
            'usedPreviousSecret' => $this->usedPreviousSecret,
            'legacyMatcherClass' => $this->legacyMatcherClass,
        ];
    }

    /** @return array{grantedScopes: ScopeSetData, usedPreviousSecret: bool, legacyMatcherClass: class-string|null} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** @throws \LogicException The result contains a host credential record. */
    public function __serialize(): never
    {
        throw new \LogicException('AuthenticationResultData must not be serialized.');
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(#[\SensitiveParameter] array $data): never
    {
        throw new \LogicException('AuthenticationResultData must not be unserialized.');
    }
}
