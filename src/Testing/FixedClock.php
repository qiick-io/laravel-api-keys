<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\ClockContract;

/** @api Test clock that returns a fixed instant. */
final class FixedClock implements ClockContract
{
    use EnsuresTestingEnvironmentTrait;

    public function __construct(private \DateTimeImmutable $now)
    {
        self::ensureTestingEnvironment();
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function set(\DateTimeImmutable $now): void
    {
        $this->now = $now;
    }
}
