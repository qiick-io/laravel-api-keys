<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

/**
 * @api Optional hook after a quiet usage write (e.g. first-use side effects).
 */
interface UsageSideEffectContract
{
    public function afterRecorded(
        ApiKeyRecordContract $record,
        ?string $ip,
        ?string $userAgent,
        bool $wasFirstUse,
    ): void;
}
