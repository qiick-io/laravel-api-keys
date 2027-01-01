<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Result of rotating a key's secret (plaintext returned once).
 *
 * Products must persist `previous_key_prefix` when set so the old token (incl.
 * a legacy prefix) stays findable during the grace window.
 * Persist the resulting expiry and clear all three expiry notice columns when
 * shouldResetExpiryNotice is true, in the same update as the new secret.
 *
 * @property-read string $newPlainText
 * @property-read string $newKeyHash
 * @property-read string|null $previousKeyHash
 */
final readonly class RotationData implements \JsonSerializable
{
    private \SensitiveParameterValue $newPlainText;

    private \SensitiveParameterValue $newKeyHash;

    private \SensitiveParameterValue $previousKeyHash;

    public function __construct(
        #[\SensitiveParameter] string $newPlainText,
        public string $newKeyPrefix,
        #[\SensitiveParameter] string $newKeyHash,
        #[\SensitiveParameter] ?string $previousKeyHash,
        public ?\DateTimeImmutable $previousKeyValidUntil,
        public \DateTimeImmutable $lastRotatedAt,
        public int $tokenVersion = TokenCodecService::DEFAULT_TOKEN_VERSION,
        public ?string $previousKeyPrefix = null,
        public string $hashAlgorithm = TokenCodecService::DEFAULT_HASH_ALGORITHM,
        public ?\DateTimeImmutable $expiresAt = null,
        public bool $shouldResetExpiryNotice = false,
    ) {
        $this->newPlainText = new \SensitiveParameterValue($newPlainText);
        $this->newKeyHash = new \SensitiveParameterValue($newKeyHash);
        $this->previousKeyHash = new \SensitiveParameterValue($previousKeyHash);
    }

    /** @internal */
    public function __get(#[\SensitiveParameter] string $name): ?string
    {
        $secret = match ($name) {
            'newPlainText' => $this->newPlainText,
            'newKeyHash' => $this->newKeyHash,
            'previousKeyHash' => $this->previousKeyHash,
            default => throw new \Error('Unknown rotation property.'),
        };

        /** @var string|null $value */
        $value = $secret->getValue();

        return $value;
    }

    /** @internal */
    public function __isset(string $name): bool
    {
        return match ($name) {
            'newPlainText', 'newKeyHash' => true,
            'previousKeyHash' => $this->previousKeyHash->getValue() !== null,
            default => false,
        };
    }

    /**
     * @return array{newKeyPrefix: string, newKeyHash: string, previousKeyHash: string|null, previousKeyValidUntil: string|null, previousKeyPrefix: string|null, lastRotatedAt: string, tokenVersion: int, hashAlgorithm: string, newPlainText: string}
     */
    public function __debugInfo(): array
    {
        return [
            'newKeyPrefix' => $this->newKeyPrefix,
            'newKeyHash' => '[REDACTED]',
            'previousKeyHash' => $this->previousKeyHash->getValue() === null ? null : '[REDACTED]',
            'previousKeyValidUntil' => $this->previousKeyValidUntil?->format(\DateTimeInterface::ATOM),
            'previousKeyPrefix' => $this->previousKeyPrefix,
            'lastRotatedAt' => $this->lastRotatedAt->format(\DateTimeInterface::ATOM),
            'tokenVersion' => $this->tokenVersion,
            'hashAlgorithm' => $this->hashAlgorithm,
            'newPlainText' => '[REDACTED]',
        ];
    }

    /**
     * @return array{newKeyPrefix: string, newKeyHash: string, previousKeyHash: string|null, previousKeyValidUntil: string|null, previousKeyPrefix: string|null, lastRotatedAt: string, tokenVersion: int, hashAlgorithm: string, newPlainText: string}
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array{newKeyPrefix: string, newKeyHash: string, previousKeyHash: string|null, previousKeyValidUntil: string|null, previousKeyPrefix: string|null, lastRotatedAt: string, tokenVersion: int, hashAlgorithm: string, newPlainText: string}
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
        throw new \LogicException('RotationData must not be unserialized; plaintext is single-use.');
    }
}
