<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\RandomSourceContract;

/** @internal Production CSPRNG: random_bytes. */
final class RandomBytesService implements RandomSourceContract
{
    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('Random byte length must be at least 1.');
        }

        return random_bytes($length);
    }
}
