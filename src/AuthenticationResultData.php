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
 *
 * @property-read ApiKeyRecordContract $record
 */
final readonly class AuthenticationResultData
{
    private \SensitiveParameterValue $record;

    /**
     * @param  class-string|null  $legacyMatcherClass
     */
    public function __construct(
        #[\SensitiveParameter] ApiKeyRecordContract $record,
        public ScopeSetData $grantedScopes,
        public bool $usedPreviousSecret,
        public ?string $legacyMatcherClass = null,
    ) {
        // Host records can expose digests through their own diagnostic methods.
        $this->record = new \SensitiveParameterValue($record);
    }

    /** @internal */
    public function __get(#[\SensitiveParameter] string $name): ApiKeyRecordContract
    {
        if ($name !== 'record') {
            throw new \Error('Unknown authentication result property.');
        }

        /** @var ApiKeyRecordContract $record */
        $record = $this->record->getValue();

        return $record;
    }

    /** @internal */
    public function __isset(string $name): bool
    {
        return $name === 'record';
    }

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
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        throw new \LogicException('AuthenticationResultData must not be unserialized; the record is omitted.');
    }
}
