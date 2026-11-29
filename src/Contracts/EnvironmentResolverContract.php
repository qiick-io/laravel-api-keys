<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;

/**
 * @api Resolves live vs test for issuance (tests inject FixedEnvironment).
 */
interface EnvironmentResolverContract
{
    public function environment(): TokenEnvironmentEnum;
}
