<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;

/** @api Test environment resolver with a fixed live/test value. */
final class FixedEnvironment implements EnvironmentResolverContract
{
    use EnsuresTestingEnvironmentTrait;

    public function __construct(private TokenEnvironmentEnum $environment)
    {
        self::ensureTestingEnvironment();
    }

    public function environment(): TokenEnvironmentEnum
    {
        return $this->environment;
    }
}
