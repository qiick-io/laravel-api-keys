<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Events;

use Qiick\ApiKeys\AuthenticationResultData;

/**
 * @api Fired by products after successful authentication of a legacy token.
 *
 * Payload never includes the plaintext token. Dispatch only when
 * {@see AuthenticationResultData::$legacyMatcherClass} is non-null —
 * never on format/hash miss.
 */
final readonly class ApiKeyLegacyTokenUsedEvent
{
    /**
     * @param  class-string  $matcherClass
     */
    public function __construct(
        public string $apiKeyId,
        public string $keyPrefix,
        public string $matcherClass,
        public \DateTimeImmutable $acceptUntil,
        public ?string $organisationId = null,
    ) {}
}
