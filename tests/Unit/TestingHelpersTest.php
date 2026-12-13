<?php

declare(strict_types=1);

use Qiick\ApiKeys\Events\ApiKeyAuthenticatedEvent;
use Qiick\ApiKeys\Events\ApiKeyExpiryNoticeSentEvent;
use Qiick\ApiKeys\Events\ApiKeyExposedEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyFormatWarningSentEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyTokenUsedEvent;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\Testing\FakeAttemptLimiter;
use Qiick\ApiKeys\Tests\Support\RegexLegacyTokenMatcher;

use function Qiick\ApiKeys\Testing\assertInsufficientScope;
use function Qiick\ApiKeys\Testing\assertInvalidToken;
use function Qiick\ApiKeys\Testing\assertIpNotAllowed;
use function Qiick\ApiKeys\Testing\assertLegacyTokenUsed;
use function Qiick\ApiKeys\Testing\assertTokenAbsentFrom;

it('assertTokenAbsentFrom rejects haystacks that still contain the token', function (): void {
    $token = 'tst_test_abcdefgh'.str_repeat('x', 32);

    assertTokenAbsentFrom(['message' => 'ok'], $token);
    assertTokenAbsentFrom('safe-string', $token);

    expect(fn () => assertTokenAbsentFrom(['leak' => $token], $token))->toThrow(Exception::class);
});

it('assert helpers pin the RFC 6750 rejection shapes', function (): void {
    assertInvalidToken(ApiKeyRejectionException::invalidToken());
    assertInsufficientScope(ApiKeyRejectionException::insufficientScope('items:read'));
    assertInsufficientScope(ApiKeyRejectionException::noUsableScopes());
    assertIpNotAllowed(ApiKeyRejectionException::ipNotAllowed());
});

it('assertLegacyTokenUsed checks the event payload', function (): void {
    $until = new DateTimeImmutable('2027-01-01T00:00:00Z');
    $event = new ApiKeyLegacyTokenUsedEvent('00000000-0000-7000-8000-000000000042', 'ek_ABCDEFGHI', RegexLegacyTokenMatcher::class, $until, organisationId: null);

    assertLegacyTokenUsed($event, 'ek_ABCDEFGHI', RegexLegacyTokenMatcher::class, $until);
});

it('ApiKeyAuthenticatedEvent carries ids without a plaintext token field', function (): void {
    $event = new ApiKeyAuthenticatedEvent(
        apiKeyId: '00000000-0000-7000-8000-000000000042',
        keyPrefix: 'tst_test_abcdefgh',
        usedPreviousSecret: false,
        clientIp: '203.0.113.10',
        organisationId: null,
    );

    expect($event->apiKeyId)->toBe('00000000-0000-7000-8000-000000000042')
        ->and(json_encode($event))->not->toContain('plainText')
        ->and(json_encode($event))->not->toContain('secret');
});

it('requires an explicit nullable organisation ID for every key event', function (string $eventClass): void {
    $parameter = new ReflectionParameter([$eventClass, '__construct'], 'organisationId');

    expect($parameter->isOptional())->toBeFalse()
        ->and($parameter->allowsNull())->toBeTrue();
})->with([
    ApiKeyAuthenticatedEvent::class,
    ApiKeyExpiryNoticeSentEvent::class,
    ApiKeyExposedEvent::class,
    ApiKeyLegacyFormatWarningSentEvent::class,
    ApiKeyLegacyTokenUsedEvent::class,
]);

it('never takes the fake attempt limiter below zero, and leaves a missing counter missing', function (): void {
    $limiter = new FakeAttemptLimiter;

    $limiter->decrement('never-hit');
    $limiter->hit('hit-once');
    $limiter->decrement('hit-once');
    $limiter->decrement('hit-once');

    expect($limiter->hitsFor('never-hit'))->toBe(0)
        ->and($limiter->remaining('never-hit', 1))->toBe(1)
        ->and($limiter->hitsFor('hit-once'))->toBe(0)
        ->and($limiter->hit('hit-once'))->toBe(1);
});
