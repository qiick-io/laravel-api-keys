<?php

declare(strict_types=1);

use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\Console\Commands\NotifyExpiringApiKeysCommand;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification;
use Qiick\ApiKeys\Testing\FakeLegacyFormatWarningGate;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Tests\Support\RecordingRecipientResolver;
use Qiick\ApiKeys\Tests\Support\ScriptedApiKeyRepository;

/**
 * The default expiry notice writes the database channel. A product that
 * follows the README install steps never creates Laravel's notifications
 * table, so a cron run must fail visibly instead of exiting 0 after every
 * send failed.
 */
it('exits non-zero when the default expiry notice cannot write the missing notifications table', function (): void {
    expect(Schema::hasTable('notifications'))->toBeFalse();

    $now = new DateTimeImmutable('2026-11-01T00:00:00+00:00');
    $record = commandRecord('n1');
    $notifiable = new class
    {
        use Notifiable;

        public function getKey(): int
        {
            return 1;
        }

        public function routeNotificationForMail(): string
        {
            return 'owner@example.com';
        }
    };
    $repository = new ScriptedApiKeyRepository([$record]);
    $resolver = new RecordingRecipientResolver([$record->publicId() => [$notifiable]]);

    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ExpiryRecipientResolverContract::class, $resolver);
    app()->instance(LegacyFormatWarningGateContract::class, new FakeLegacyFormatWarningGate);
    app()->instance(ClockContract::class, new FixedClock($now));

    config([
        'mail.default' => 'array',
        'api-keys.expiry.notice_days' => 7,
        'api-keys.expiry.claim_lease_seconds' => 900,
        'api-keys.expiry.recipients' => ['owner'],
        'api-keys.expiry.notification' => ApiKeyExpiringNotification::class,
        'api-keys.legacy.accept_until' => null,
        'api-keys.legacy.warn_days_before' => 0,
    ]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('notification_failed')
        ->expectsOutputToContain('Expiry notices sent: 0')
        ->assertFailed();
});

it('exits zero when at least one expiry notice went out', function (): void {
    $records = [commandRecord('m1'), commandRecord('m2')];
    $working = new class
    {
        use Notifiable;

        public function getKey(): int
        {
            return 1;
        }

        public function routeNotificationForMail(): string
        {
            return 'owner@example.com';
        }
    };
    app()->instance(ApiKeyRepositoryContract::class, new ScriptedApiKeyRepository($records));
    app()->instance(ExpiryRecipientResolverContract::class, new class($records[0]->publicId(), $working) implements ExpiryRecipientResolverContract
    {
        public function __construct(private string $brokenPublicId, private object $working) {}

        public function recipientsFor(ApiKeyRecordContract $record, array $roles): iterable
        {
            return $record->publicId() === $this->brokenPublicId
                ? throw new RuntimeException('Resolver unavailable.')
                : [$this->working];
        }
    });
    app()->instance(LegacyFormatWarningGateContract::class, new FakeLegacyFormatWarningGate);
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable('2026-11-01T00:00:00+00:00')));
    Notification::fake();

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('notification_failed')
        ->expectsOutputToContain('Expiry notices sent: 1')
        ->assertSuccessful();
});
