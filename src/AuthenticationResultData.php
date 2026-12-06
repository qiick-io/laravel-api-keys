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
final readonly class AuthenticationResultData
{
    /**
     * @param  class-string|null  $legacyMatcherClass
     */
    public function __construct(
        public ApiKeyRecordContract $record,
        public ScopeSetData $grantedScopes,
        public bool $usedPreviousSecret,
        public ?string $legacyMatcherClass = null,
    ) {}
}
