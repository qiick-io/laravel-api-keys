<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\RandomSourceContract;

/**
 * @api Deterministic CSPRNG seam for issuance tests.
 *
 * Each call to bytes() consumes the next chunk from the seed stream (repeating
 * when exhausted). Same seed → same alphabet lengths from TokenCodecService.
 */
final class FixedRandomSource implements RandomSourceContract
{
    use EnsuresTestingEnvironmentTrait;

    private int $offset = 0;

    public function __construct(private string $seed)
    {
        self::ensureTestingEnvironment();

        if ($this->seed === '') {
            throw new \InvalidArgumentException('FixedRandomSource seed must not be empty.');
        }
    }

    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \InvalidArgumentException('Random byte length must be at least 1.');
        }

        $output = '';
        $seedLength = strlen($this->seed);

        while (strlen($output) < $length) {
            $output .= $this->seed[$this->offset % $seedLength];
            $this->offset++;
        }

        return $output;
    }
}
