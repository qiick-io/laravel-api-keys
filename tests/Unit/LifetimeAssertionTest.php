<?php

declare(strict_types=1);

use Qiick\ApiKeys\ConfigLifetimePolicy;
use Qiick\ApiKeys\LifetimeAssertionService;

mutates(LifetimeAssertionService::class);

it('lets an issuance through when the policy allows its expiry', function (): void {
    $now = new DateTimeImmutable('2026-01-15T12:00:00Z');

    LifetimeAssertionService::assertAllows(new ConfigLifetimePolicy(30), $now->modify('+30 days'), $now);
    LifetimeAssertionService::assertAllows(new ConfigLifetimePolicy(null), null, $now);

    expect(true)->toBeTrue();
});

it('refuses an issuance whose expiry the policy does not allow', function (?string $expiresIn): void {
    $now = new DateTimeImmutable('2026-01-15T12:00:00Z');
    $expiresAt = $expiresIn === null ? null : $now->modify($expiresIn);

    expect(fn () => LifetimeAssertionService::assertAllows(new ConfigLifetimePolicy(30), $expiresAt, $now))
        ->toThrow(InvalidArgumentException::class, 'The API key expiry exceeds the lifetime policy.');
})->with([
    'one second too late' => ['+30 days +1 second'],
    'no expiry under a policy' => [null],
]);

it('refuses an expiry that is not in the future, with or without a lifetime policy', function (?int $maxLifetimeDays): void {
    $now = new DateTimeImmutable('2026-01-15T12:00:00Z');
    $policy = new ConfigLifetimePolicy($maxLifetimeDays);

    foreach ([$now, $now->modify('-6 years')] as $expiresAt) {
        expect(fn () => LifetimeAssertionService::assertAllows($policy, $expiresAt, $now))
            ->toThrow(InvalidArgumentException::class, 'The API key expiry must be in the future.');
    }

    LifetimeAssertionService::assertAllows($policy, $now->modify('+1 second'), $now);
})->with(['no maximum' => [null], '90 days' => [90]]);
