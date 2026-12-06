<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Events;

/**
 * @api Fired after a legacy-format warning is sent ahead of the cut-off.
 *
 * Never carries secret material.
 */
final readonly class ApiKeyLegacyFormatWarningSentEvent
{
    public function __construct(
        public string $apiKeyId,
        public \DateTimeImmutable $acceptUntil,
        public \DateTimeImmutable $warnedAt,
        public ?string $organisationId = null,
    ) {}
}
