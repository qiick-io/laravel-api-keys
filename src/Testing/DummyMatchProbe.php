<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\TokenCodecService;

/**
 * @api Test seam for {@see TokenCodecService::performDummyMatch}.
 */
final class DummyMatchProbe
{
    use EnsuresTestingEnvironmentTrait;

    public int $calls = 0;

    public function __construct()
    {
        self::ensureTestingEnvironment();
    }

    public function record(): void
    {
        $this->calls++;
    }
}
