<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;

/** @api In-memory vocabulary for tests and examples. */
final class ArrayScopeVocabulary implements ScopeVocabularyContract
{
    use EnsuresTestingEnvironmentTrait;

    /**
     * @param  list<string>  $scopes
     */
    public function __construct(private array $scopes)
    {
        self::ensureTestingEnvironment();
    }

    public function all(): array
    {
        return $this->scopes;
    }

    public function contains(string $value): bool
    {
        return in_array($value, $this->scopes, true);
    }
}
