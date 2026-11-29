<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Enums;

/**
 * @api Live vs test segment embedded in issued tokens.
 */
enum TokenEnvironmentEnum: string
{
    case Live = 'live';
    case Test = 'test';
}
