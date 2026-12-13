<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Enums;

/**
 * @api Result of comparing a presented token to stored hashes (current / grace previous).
 */
enum TokenMatchEnum: string
{
    case None = 'none';
    case Current = 'current';
    case Previous = 'previous';
}
