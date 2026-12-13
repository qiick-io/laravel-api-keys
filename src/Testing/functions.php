<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Enums\KeyRejectionCodeEnum;
use Qiick\ApiKeys\Events\ApiKeyLegacyTokenUsedEvent;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;

/**
 * @param  mixed  $haystack  string, array, or json_encodeable value
 */
function assertTokenAbsentFrom(mixed $haystack, string $token): void
{
    if ($token === '') {
        throw new \InvalidArgumentException('Token under assertion must not be empty.');
    }

    $encoded = is_string($haystack)
        ? $haystack
        : json_encode($haystack, JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain($token);
}

function assertInvalidToken(ApiKeyRejectionException $rejection): void
{
    expect($rejection->getStatusCode())->toBe(401)
        ->and($rejection->errorCode())->toBe(KeyRejectionCodeEnum::InvalidToken->value)
        ->and($rejection->render()->headers->get('WWW-Authenticate'))->toContain('invalid_token');
}

function assertInsufficientScope(ApiKeyRejectionException $rejection): void
{
    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe(KeyRejectionCodeEnum::InsufficientScope->value)
        ->and($rejection->render()->headers->get('WWW-Authenticate'))->toContain('insufficient_scope');
}

function assertIpNotAllowed(ApiKeyRejectionException $rejection): void
{
    expect($rejection->getStatusCode())->toBe(403)
        ->and($rejection->errorCode())->toBe(KeyRejectionCodeEnum::IpNotAllowed->value)
        ->and($rejection->render()->headers->get('WWW-Authenticate'))->toBeNull();
}

/**
 * @param  class-string  $matcherClass
 */
function assertLegacyTokenUsed(
    ApiKeyLegacyTokenUsedEvent $event,
    string $keyPrefix,
    string $matcherClass,
    \DateTimeImmutable $acceptUntil,
): void {
    expect($event->keyPrefix)->toBe($keyPrefix)
        ->and($event->matcherClass)->toBe($matcherClass)
        ->and($event->acceptUntil->getTimestamp())->toBe($acceptUntil->getTimestamp());
}
