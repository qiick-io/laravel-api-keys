<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;

/**
 * @api Canonical token parts after a successful parse (never logged as a whole).
 *
 * @property-read string $secret
 */
final readonly class ParsedTokenData implements \JsonSerializable
{
    private \SensitiveParameterValue $secret;

    public function __construct(
        public string $productPrefix,
        public TokenEnvironmentEnum $environment,
        public string $publicId,
        #[\SensitiveParameter] string $secret,
        public string $keyPrefix,
    ) {
        $this->secret = new \SensitiveParameterValue($secret);
    }

    /** @internal */
    public function __get(#[\SensitiveParameter] string $name): string
    {
        if ($name !== 'secret') {
            throw new \Error('Unknown parsed token property.');
        }

        /** @var string $secret */
        $secret = $this->secret->getValue();

        return $secret;
    }

    /** @internal */
    public function __isset(string $name): bool
    {
        return $name === 'secret';
    }

    /**
     * @return array{productPrefix: string, environment: string, publicId: string, secret: string, keyPrefix: string}
     */
    public function __debugInfo(): array
    {
        return [
            'productPrefix' => $this->productPrefix,
            'environment' => $this->environment->value,
            'publicId' => $this->publicId,
            'secret' => '[REDACTED]',
            'keyPrefix' => $this->keyPrefix,
        ];
    }

    /**
     * @return array{productPrefix: string, environment: string, publicId: string, secret: string, keyPrefix: string}
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array{productPrefix: string, environment: string, publicId: string, secret: string, keyPrefix: string}
     */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        throw new \LogicException('ParsedTokenData must not be unserialized; the secret is single-use.');
    }
}
