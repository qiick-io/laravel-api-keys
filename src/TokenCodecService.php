<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Contracts\LegacyTokenMatcherContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\Enums\TokenMatchEnum;

/**
 * @api Issues, parses and verifies API key secrets on plain values.
 *
 * Environment precedence for issue(): explicit argument > EnvironmentResolverContract > error.
 * Product prefix is constructor-injected (configurable 3-letter).
 *
 * Token shapes:
 * - version 1: `{product}_{live|test}_{id}{secret}` (id 8, secret 32, A–Za–z0–9)
 * - version 2 (default): same plus a 6-character base62 CRC32 checksum (GitHub construction)
 *
 * The stored digest covers the full presented token, including checksum.
 * New digests use a self-describing `$algorithm$v=1$<lowercase hex>` format.
 * A bare 64-character lowercase hex digest still verifies as legacy SHA-256.
 * Each slot (current, previous) is verified by its own stored format; an unknown
 * tag or version fails closed.
 * Parsing is shape-based; the row's `token_version` is known only after prefix lookup.
 */
final class TokenCodecService
{
    // Pest gives constant declarations no line coverage, so a mutant here is never run;
    // TokenCodecTest pins every value and the token shapes built from them.
    public const int ID_LENGTH = 8; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int SECRET_LENGTH = 32; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int CHECKSUM_LENGTH = 6; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int DEFAULT_TOKEN_VERSION = 2; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** Versions new tokens can be issued in: 1 canonical, 2 canonical with checksum. */
    public const array ISSUABLE_TOKEN_VERSIONS = [1, 2]; // @pest-mutate-ignore: IncrementInteger,DecrementInteger,RemoveArrayItem

    /** Versions a stored row may carry and still verify: 0 legacy, plus the issuable ones. */
    public const array SUPPORTED_TOKEN_VERSIONS = [0, ...self::ISSUABLE_TOKEN_VERSIONS]; // @pest-mutate-ignore: IncrementInteger,DecrementInteger,RemoveArrayItem

    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public const string DEFAULT_HASH_ALGORITHM = 'sha256';

    /** Algorithms understood by both writers and readers of the v1 digest format. */
    public const array SUPPORTED_HASH_ALGORITHMS = ['sha256', 'sha384', 'sha512']; // @pest-mutate-ignore: RemoveArrayItem

    /** Tag for the default issuance algorithm. */
    public const string DIGEST_TAG = '$sha256$v=1$';

    /**
     * Fixed miss digest so "no candidate" and "hash miss" spend comparable compare work.
     * Not a real key hash.
     */
    private const string DUMMY_DIGEST = '0000000000000000000000000000000000000000000000000000000000000000';

    /** @var list<LegacyTokenMatcherContract> */
    private array $legacyMatchers;

    /**
     * @param  list<LegacyTokenMatcherContract>  $legacyMatchers
     * @param  null|callable(): void  $onDummyMatch  test seam only
     * @param  \DateTimeImmutable|null  $legacyAcceptUntil  Package cut-off from
     *                                                      `api-keys.legacy.accept_until`. When set, a matcher is rejected at
     *                                                      `now >= min(config, matcher->acceptUntil())` regardless of
     *                                                      {@see LegacyTokenMatcherContract::isAccepting()}.
     */
    public function __construct(
        private string $productPrefix,
        private EnvironmentResolverContract $environment,
        private RandomSourceContract $random,
        array $legacyMatchers = [],
        private mixed $onDummyMatch = null,
        private ?\DateTimeImmutable $legacyAcceptUntil = null,
        private int $defaultTokenVersion = self::DEFAULT_TOKEN_VERSION,
        private string $hashAlgorithm = self::DEFAULT_HASH_ALGORITHM,
    ) {
        if (preg_match('/^[a-z]{3}$/D', $this->productPrefix) !== 1) {
            throw new \InvalidArgumentException('API key product prefix must be exactly three lowercase letters.');
        }

        if (! in_array($this->defaultTokenVersion, self::ISSUABLE_TOKEN_VERSIONS, true)) {
            throw new \InvalidArgumentException('API key default token version must be 1 or 2.');
        }

        if (! in_array($this->hashAlgorithm, self::SUPPORTED_HASH_ALGORITHMS, true)) {
            throw new \InvalidArgumentException('API key issuance uses an unsupported digest algorithm.');
        }

        $this->legacyMatchers = $legacyMatchers;
    }

    public function issue(?TokenEnvironmentEnum $override = null, ?int $tokenVersion = null): GeneratedTokenData
    {
        $environment = $override ?? $this->environment->environment();
        $publicId = $this->randomAlphabet(self::ID_LENGTH);
        $keyPrefix = $this->productPrefix.'_'.$environment->value.'_'.$publicId;

        return $this->reissueForPrefix($keyPrefix, $tokenVersion);
    }

    public function reissueForPrefix(string $keyPrefix, ?int $tokenVersion = null): GeneratedTokenData
    {
        $version = $tokenVersion ?? $this->defaultTokenVersion;

        if ($version !== 1 && $version !== 2) {
            throw new \InvalidArgumentException('API key token version must be 1 or 2.');
        }

        $body = $keyPrefix.$this->randomAlphabet(self::SECRET_LENGTH);
        $plainText = $version === 2 ? $body.$this->checksumFor($body) : $body;

        return new GeneratedTokenData(
            plainText: $plainText,
            keyPrefix: $keyPrefix,
            keyHash: $this->hash($plainText),
            tokenVersion: $version,
            hashAlgorithm: $this->hashAlgorithm,
        );
    }

    /**
     * Whether a stored key_prefix matches this codec’s canonical shape.
     */
    public function isCanonicalKeyPrefix(string $keyPrefix): bool
    {
        $product = preg_quote($this->productPrefix, '/');
        $idLength = self::ID_LENGTH;

        return preg_match('/^'.$product.'_(?:live|test)_[A-Za-z0-9]{'.$idLength.'}$/D', $keyPrefix) === 1;
    }

    /**
     * Whether a stored key_prefix is canonical, or recognised by an accepting
     * legacy matcher at `$now`. Matchers are asked with the prefix alone (no
     * secret-length probes): a matcher that only accepts a full token shape
     * will not recognise a stored prefix for rotation.
     */
    public function isValidKeyPrefix(string $keyPrefix, \DateTimeImmutable $now): bool
    {
        if ($this->isCanonicalKeyPrefix($keyPrefix)) {
            return true;
        }

        foreach ($this->legacyMatchers as $matcher) {
            if (! $this->legacyStillAccepted($matcher, $now)) {
                continue;
            }

            if ($matcher->prefixOf($keyPrefix) === $keyPrefix) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the stored key_prefix for a presented token. `$now` is required so
     * the package cut-off is never skipped: a legacy matcher past `accept_until` no longer recognises a token.
     */
    public function prefixOf(
        #[\SensitiveParameter] string $presentedToken,
        \DateTimeImmutable $now,
    ): ?string {
        $canonical = $this->matchCanonicalShape($presentedToken);

        if ($canonical !== null) {
            return $canonical['prefix'];
        }

        foreach ($this->legacyMatchers as $matcher) {
            if (! $this->legacyStillAccepted($matcher, $now)) {
                continue;
            }

            $prefix = $matcher->prefixOf($presentedToken);

            if ($prefix !== null && $this->isUsableMatcherPrefix($presentedToken, $prefix, $matcher)) {
                return $prefix;
            }
        }

        return null;
    }

    /**
     * First legacy matcher still accepting that recognises the token.
     * Returns null for canonical tokens — products dispatch
     * {@see Events\ApiKeyLegacyTokenUsedEvent} only after successful authentication when
     * {@see AuthenticationResultData::$legacyMatcherClass} is non-null.
     */
    public function legacyMatcherFor(
        #[\SensitiveParameter] string $presentedToken,
        \DateTimeImmutable $now,
    ): ?LegacyTokenMatcherContract {
        if ($this->matchCanonicalShape($presentedToken) !== null) {
            return null;
        }

        foreach ($this->legacyMatchers as $matcher) {
            if (! $this->legacyStillAccepted($matcher, $now)) {
                continue;
            }

            $prefix = $matcher->prefixOf($presentedToken);

            if ($prefix !== null && $this->isUsableMatcherPrefix($presentedToken, $prefix, $matcher)) {
                return $matcher;
            }
        }

        return null;
    }

    /**
     * Floor for matcher-declared secret remainders (blocks near-whole-token "prefixes").
     */
    private const int MIN_LEGACY_SECRET_REMAINDER = 20; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /**
     * Accepted only when {@see LegacyTokenMatcherContract::isAccepting} is true **and**
     * `$now < min(config cut-off, matcher->acceptUntil())` (exactly-at = rejected).
     * Products can stop legacy early via `isAccepting`; config is a hard ceiling.
     */
    private function legacyStillAccepted(LegacyTokenMatcherContract $matcher, \DateTimeImmutable $now): bool
    {
        if (! $matcher->isAccepting($now)) {
            return false;
        }

        $matcherUntil = $matcher->acceptUntil();
        // Equivalent mutant: when both cut-offs are equal, min() picks the same instant either way.
        $until = $this->legacyAcceptUntil === null || $matcherUntil < $this->legacyAcceptUntil // @pest-mutate-ignore: SmallerToSmallerOrEqual
            ? $matcherUntil
            : $this->legacyAcceptUntil;

        return $now < $until;
    }

    /**
     * Matcher output must be a strict prefix of the token, leaving at least
     * max(20, {@see LegacyTokenMatcherContract::secretLength()}) characters.
     */
    private function isUsableMatcherPrefix(
        #[\SensitiveParameter] string $token,
        string $prefix,
        LegacyTokenMatcherContract $matcher,
    ): bool {
        if ($prefix === '' || $prefix === $token || ! str_starts_with($token, $prefix)) {
            return false;
        }

        $minRemainder = max(self::MIN_LEGACY_SECRET_REMAINDER, $matcher->secretLength());

        return (strlen($token) - strlen($prefix)) >= $minRemainder;
    }

    public function parse(#[\SensitiveParameter] string $presentedToken): ?ParsedTokenData
    {
        $matches = $this->matchCanonicalShape($presentedToken);

        if ($matches === null) {
            return null;
        }

        // Pattern guarantees `{product}_{live|test}_{id}` — three underscore-separated parts,
        // with the environment segment always a TokenEnvironmentEnum value.
        $keyPrefix = $matches['prefix'];
        [$productPrefix, $environmentValue, $publicId] = explode('_', $keyPrefix);

        return new ParsedTokenData(
            productPrefix: $productPrefix,
            environment: TokenEnvironmentEnum::from($environmentValue),
            publicId: $publicId,
            secret: $matches['secret'],
            keyPrefix: $keyPrefix,
        );
    }

    /**
     * The tagged digest to store in `key_hash` for newly issued tokens.
     */
    public function hash(#[\SensitiveParameter] string $presentedToken): string
    {
        return $this->taggedDigest($presentedToken, $this->hashAlgorithm);
    }

    /**
     * Every stored form of this token's digest, for a product query that looks a
     * row up by digest instead of by prefix (`whereIn('key_hash', ...)`, one
     * indexed query): the writer's tagged form first, then other supported
     * tagged forms and bare legacy SHA-256 hex. Verify the row found with
     * {@see self::match()}; the lookup alone authenticates nothing.
     *
     * @return list<string>
     */
    public function lookupDigests(#[\SensitiveParameter] string $presentedToken): array
    {
        $algorithms = array_unique([$this->hashAlgorithm, ...self::SUPPORTED_HASH_ALGORITHMS]);
        $digests = [];

        foreach ($algorithms as $algorithm) {
            $digests[] = $this->taggedDigest($presentedToken, $algorithm);
        }

        $digests[] = hash(self::DEFAULT_HASH_ALGORITHM, $presentedToken);

        return $digests;
    }

    /**
     * Always runs hash_equals against a dummy digest when TokenMatchEnum::None
     * so "no candidate" and "hash miss" spend comparable compare work.
     *
     * Unknown `$hashAlgorithm` fails closed (TokenMatchEnum::None) after a dummy compare.
     * The row's `hash_algorithm` names the current slot's algorithm; each slot's
     * digest is then verified by its own stored format, so a grace digest
     * written in an older format keeps verifying after the current one moves on.
     */
    public function match(
        #[\SensitiveParameter] string $presentedToken,
        string $keyHash,
        ?string $previousKeyHash,
        ?\DateTimeImmutable $previousKeyValidUntil,
        \DateTimeImmutable $now,
        string $hashAlgorithm = self::DEFAULT_HASH_ALGORITHM,
    ): TokenMatchEnum {
        if (! in_array($hashAlgorithm, self::SUPPORTED_HASH_ALGORITHMS, true)) {
            // Timing-only (equivalent mutant): the compare evens out response time, no result depends on it.
            $this->spendCompare(hash(self::DEFAULT_HASH_ALGORITHM, $presentedToken)); // @pest-mutate-ignore: RemoveMethodCall

            return TokenMatchEnum::None;
        }

        $presentedHash = hash($hashAlgorithm, $presentedToken);

        if ($this->digestMatches($keyHash, $presentedHash, $hashAlgorithm)) {
            return TokenMatchEnum::Current;
        }

        if (
            $previousKeyHash !== null
            && $previousKeyValidUntil !== null
            && $now < $previousKeyValidUntil
            && $this->previousDigestMatches($previousKeyHash, $presentedToken, $presentedHash, $hashAlgorithm)
        ) {
            return TokenMatchEnum::Previous;
        }

        // Timing-only (equivalent mutant): evens out the miss path against a previous-hash hit.
        $this->spendCompare($presentedHash); // @pest-mutate-ignore: RemoveMethodCall

        return TokenMatchEnum::None;
    }

    /**
     * Whether a stored row's current secret can verify at all: a supported
     * `token_version`, a supported `hash_algorithm` and a digest in the form
     * {@see match()} compares for that algorithm (its own tag, or bare SHA-256).
     * The grace slot trusts the digest's own tag instead of `hash_algorithm`, so
     * rotation must move only a digest that passes this check; any other secret
     * is already refused and must not come back as the previous secret.
     */
    public static function isVerifiableCurrentDigest(string $keyHash, string $hashAlgorithm, int $tokenVersion): bool
    {
        if (! in_array($tokenVersion, self::SUPPORTED_TOKEN_VERSIONS, true) || ! in_array($hashAlgorithm, self::SUPPORTED_HASH_ALGORITHMS, true)) {
            return false;
        }

        // Equivalent mutant: any input gives the same digest length.
        $hex = '[0-9a-f]{'.strlen(hash($hashAlgorithm, '')).'}'; // @pest-mutate-ignore: EmptyStringToNotEmpty

        return preg_match('/\A\$'.$hashAlgorithm.'\$v=1\$'.$hex.'\z/', $keyHash) === 1
            || ($hashAlgorithm === self::DEFAULT_HASH_ALGORITHM && preg_match('/\A'.$hex.'\z/', $keyHash) === 1);
    }

    /**
     * Compare against the exact tagged representation. Bare digests belong to
     * legacy SHA-256 only. The caller adds a dummy comparison on every miss.
     */
    private function digestMatches(string $storedDigest, string $presentedHash, string $algorithm): bool
    {
        return hash_equals($storedDigest, $this->digestTag($algorithm).$presentedHash)
            || ($algorithm === self::DEFAULT_HASH_ALGORITHM && hash_equals($storedDigest, $presentedHash));
    }

    /**
     * Inspect only the stored tag and select a supported verifier. Reuse the
     * current slot's computation when the algorithms are the same.
     */
    private function previousDigestMatches(
        string $storedDigest,
        #[\SensitiveParameter] string $presentedToken,
        string $presentedHash,
        string $currentAlgorithm,
    ): bool {
        $algorithm = preg_match('/\A\$([a-z0-9-]+)\$v=1\$/', $storedDigest, $tag) === 1
            ? $tag[1]
            : self::DEFAULT_HASH_ALGORITHM;

        if (! in_array($algorithm, self::SUPPORTED_HASH_ALGORITHMS, true)) {
            return false;
        }

        $previousHash = $algorithm === $currentAlgorithm ? $presentedHash : hash($algorithm, $presentedToken);

        return $this->digestMatches($storedDigest, $previousHash, $algorithm);
    }

    private function taggedDigest(#[\SensitiveParameter] string $presentedToken, string $algorithm): string
    {
        return $this->digestTag($algorithm).hash($algorithm, $presentedToken);
    }

    private function digestTag(string $algorithm): string
    {
        return '$'.$algorithm.'$v=1$';
    }

    /**
     * Constant-ish miss helper used when the repository returns no candidates.
     */
    public function performDummyMatch(#[\SensitiveParameter] string $presentedToken): void
    {
        if (is_callable($this->onDummyMatch)) {
            ($this->onDummyMatch)();
        }

        // Timing-only (equivalent mutant): the onDummyMatch probe above is what tests observe.
        $this->spendCompare(hash(self::DEFAULT_HASH_ALGORITHM, $presentedToken)); // @pest-mutate-ignore: RemoveMethodCall
    }

    private function spendCompare(string $presentedHash): void
    {
        // Equalises compare work on a miss; both branches are no-ops, so negating the condition is equivalent.
        if (hash_equals(str_pad(self::DUMMY_DIGEST, strlen($presentedHash), '0'), $presentedHash)) { // @pest-mutate-ignore: IfNegated
            return;
        }
    }

    /**
     * Match version 1 or version 2 canonical shapes. Version 2 requires a valid CRC32.
     *
     * @return array{prefix: string, secret: string}|null
     */
    private function matchCanonicalShape(
        #[\SensitiveParameter] string $presentedToken,
    ): ?array {
        $product = preg_quote($this->productPrefix, '/');
        $idLength = self::ID_LENGTH;
        $secretLength = self::SECRET_LENGTH;
        $checksumLength = self::CHECKSUM_LENGTH;

        $version2 = '/^(?<prefix>'.$product.'_(?:live|test)_[A-Za-z0-9]{'.$idLength.'})(?<secret>[A-Za-z0-9]{'.$secretLength.'})(?<checksum>[A-Za-z0-9]{'.$checksumLength.'})$/D';

        if (preg_match($version2, $presentedToken, $version2Matches) === 1) {
            $body = $version2Matches['prefix'].$version2Matches['secret'];

            if (! hash_equals($this->checksumFor($body), $version2Matches['checksum'])) {
                return null;
            }

            return [
                'prefix' => $version2Matches['prefix'],
                'secret' => $version2Matches['secret'],
            ];
        }

        $version1 = '/^(?<prefix>'.$product.'_(?:live|test)_[A-Za-z0-9]{'.$idLength.'})(?<secret>[A-Za-z0-9]{'.$secretLength.'})$/D';

        if (preg_match($version1, $presentedToken, $version1Matches) === 1) {
            return [
                'prefix' => $version1Matches['prefix'],
                'secret' => $version1Matches['secret'],
            ];
        }

        return null;
    }

    /**
     * GitHub-style CRC32 of the token without the trailing checksum, as 6 base62 chars.
     */
    public function checksumFor(#[\SensitiveParameter] string $tokenWithoutChecksum): string
    {
        $crc = crc32($tokenWithoutChecksum) & 0xFFFFFFFF;
        $alphabet = self::ALPHABET;
        $alphabetLength = strlen($alphabet);
        $output = '';

        for ($index = 0; $index < self::CHECKSUM_LENGTH; $index++) {
            $output = $alphabet[$crc % $alphabetLength].$output;
            $crc = intdiv($crc, $alphabetLength);
        }

        return $output;
    }

    /**
     * Maps CSPRNG bytes onto the base62 alphabet without modulo bias.
     *
     * Rejection sampling: only bytes in 0..(62*4 - 1) = 0..247 are kept
     * (248..255 discarded and refilled), so each alphabet index is equally likely.
     * Draws a fixed chunk each round so a mid-chunk `break` at the exact length
     * is load-bearing (surplus bytes in the chunk must not be consumed).
     */
    private function randomAlphabet(int $length): string
    {
        $alphabetLength = strlen(self::ALPHABET);
        // 62 * 4 = 248: largest multiple of the alphabet size that fits in a byte.
        $unbiasedLimit = 248;
        $output = '';

        while (strlen($output) < $length) {
            $bytes = $this->random->bytes(32);

            for ($index = 0, $count = strlen($bytes); $index < $count; $index++) {
                $value = ord($bytes[$index]);

                if ($value >= $unbiasedLimit) {
                    continue;
                }

                $output .= self::ALPHABET[$value % $alphabetLength];

                if (strlen($output) === $length) {
                    break;
                }
            }
        }

        return $output;
    }
}
