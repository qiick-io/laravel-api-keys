<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Plaintext returned once; never stored; redacted in debug / JSON / serialize.
 *
 * @property-read string $plainText
 * @property-read string $keyHash
 */
final readonly class GeneratedTokenData implements \JsonSerializable
{
    private \SensitiveParameterValue $plainText;

    private \SensitiveParameterValue $keyHash;

    public function __construct(
        #[\SensitiveParameter] string $plainText,
        public string $keyPrefix,
        #[\SensitiveParameter] string $keyHash,
        public int $tokenVersion = TokenCodecService::DEFAULT_TOKEN_VERSION,
        public string $hashAlgorithm = TokenCodecService::DEFAULT_HASH_ALGORITHM,
    ) {
        $this->plainText = new \SensitiveParameterValue($plainText);
        $this->keyHash = new \SensitiveParameterValue($keyHash);
    }

    /** @internal */
    public function __get(#[\SensitiveParameter] string $name): string
    {
        $secret = match ($name) {
            'plainText' => $this->plainText,
            'keyHash' => $this->keyHash,
            default => throw new \Error('Unknown token property.'),
        };

        /** @var string $value */
        $value = $secret->getValue();

        return $value;
    }

    /** @internal */
    public function __isset(string $name): bool
    {
        return $name === 'plainText' || $name === 'keyHash';
    }

    /**
     * @return array{keyPrefix: string, keyHash: string, tokenVersion: int, hashAlgorithm: string, plainText: string}
     */
    public function __debugInfo(): array
    {
        return [
            'keyPrefix' => $this->keyPrefix,
            'keyHash' => '[REDACTED]',
            'tokenVersion' => $this->tokenVersion,
            'hashAlgorithm' => $this->hashAlgorithm,
            'plainText' => '[REDACTED]',
        ];
    }

    /**
     * @return array{keyPrefix: string, keyHash: string, tokenVersion: int, hashAlgorithm: string, plainText: string}
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array{keyPrefix: string, keyHash: string, tokenVersion: int, hashAlgorithm: string, plainText: string}
     */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @param  array{keyPrefix?: string, keyHash?: string, tokenVersion?: int, hashAlgorithm?: string, plainText?: string}  $data
     */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        throw new \LogicException('GeneratedTokenData must not be unserialized; plaintext is single-use.');
    }
}
