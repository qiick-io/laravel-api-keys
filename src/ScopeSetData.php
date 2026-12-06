<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;

/**
 * @api Fail-closed set of granted scopes.
 *
 * parseStored → empty when: not a list; empty; any element not a string;
 * any element failing PATTERN; any element not exactly in vocabulary;
 * any duplicate value; any leading/trailing/internal whitespace;
 * any case variant (e.g. Users:Read). No silent trim/lower.
 * Highest-per-resource after successful parse (write drops sibling read).
 *
 * {@see parseStoredExpanded} skips the collapse so callers can narrow against
 * an owner ceiling first (write may demote to read) then {@see collapsed()}.
 */
final readonly class ScopeSetData
{
    /**
     * @param  list<ScopeData>  $scopes
     */
    public function __construct(public array $scopes) {}

    public static function parseStored(mixed $stored, ScopeVocabularyContract $vocabulary): self
    {
        return self::parseStoredExpanded($stored, $vocabulary)->collapsed();
    }

    /**
     * Same fail-closed validation as {@see parseStored}, without highest-per-resource.
     */
    public static function parseStoredExpanded(mixed $stored, ScopeVocabularyContract $vocabulary): self
    {
        if (! is_array($stored) || $stored === [] || ! array_is_list($stored)) {
            return new self([]);
        }

        /** @var list<string> $seen */
        $seen = [];
        $parsed = [];

        foreach ($stored as $element) {
            if (! is_string($element)) {
                return new self([]);
            }

            $scope = ScopeData::tryFromString($element);

            if ($scope === null) {
                return new self([]);
            }

            if (! $vocabulary->contains($element)) {
                return new self([]);
            }

            if (in_array($element, $seen, true)) {
                return new self([]);
            }

            $seen[] = $element;
            $parsed[] = $scope;
        }

        return new self($parsed);
    }

    public function allows(ScopeData $required): bool
    {
        foreach ($this->scopes as $scope) {
            if ($scope->satisfies($required)) {
                return true;
            }
        }

        return false;
    }

    public function isEmpty(): bool
    {
        return $this->scopes === [];
    }

    /**
     * @return list<string>
     */
    public function values(): array
    {
        return array_map(
            static fn (ScopeData $scope): string => $scope->value(),
            $this->scopes,
        );
    }

    /**
     * Values offered to {@see Contracts\KeyAuthorizerContract::scopesCreatorMayGrant}:
     * every stored atom plus an implied `:read` when `:write` is present.
     *
     * @return list<string>
     */
    public function valuesOfferedToAuthorizer(): array
    {
        $offered = $this->values();

        foreach ($this->scopes as $scope) {
            if ($scope->action !== 'write') {
                continue;
            }

            $impliedRead = $scope->resource.':read';

            if (! in_array($impliedRead, $offered, true)) {
                $offered[] = $impliedRead;
            }
        }

        return $offered;
    }

    /**
     * Keep atoms the ceiling still allows; demote write→read when only read remains.
     * Results are unique by value (no duplicated `items:read` after demotion).
     *
     * @param  list<string>  $allowedValues
     */
    public function narrowedTo(array $allowedValues): self
    {
        $kept = [];
        /** @var list<string> $seen */
        $seen = [];

        foreach ($this->scopes as $scope) {
            if (in_array($scope->value(), $allowedValues, true)) {
                $this->appendUnique($kept, $seen, $scope);

                continue;
            }

            if ($scope->action === 'write') {
                $impliedRead = $scope->resource.':read';

                if (in_array($impliedRead, $allowedValues, true)) {
                    $read = ScopeData::tryFromString($impliedRead);

                    if ($read !== null) {
                        $this->appendUnique($kept, $seen, $read);
                    }
                }
            }
        }

        return new self($kept);
    }

    public function collapsed(): self
    {
        return new self(self::highestPerResource($this->scopes));
    }

    /**
     * @param  list<ScopeData>  $kept
     * @param  list<string>  $seen
     */
    private function appendUnique(array &$kept, array &$seen, ScopeData $scope): void
    {
        $value = $scope->value();

        if (in_array($value, $seen, true)) {
            return;
        }

        $seen[] = $value;
        $kept[] = $scope;
    }

    /**
     * @param  list<ScopeData>  $scopes
     * @return list<ScopeData>
     */
    private static function highestPerResource(array $scopes): array
    {
        $values = array_map(static fn (ScopeData $scope): string => $scope->value(), $scopes);

        return array_values(array_filter(
            $scopes,
            static function (ScopeData $scope) use ($values): bool {
                if ($scope->action !== 'read') {
                    return true;
                }

                return ! in_array($scope->resource.':write', $values, true);
            },
        ));
    }
}
