<?php

declare(strict_types=1);

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Qiick\ApiKeys\Console\Commands\NotifyExpiringApiKeysCommand;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\LegacyFormatWarningGateContract;
use Qiick\ApiKeys\Contracts\RandomSourceContract;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;
use Qiick\ApiKeys\Events\ApiKeyExpiryNoticeSentEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyFormatWarningSentEvent;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification;
use Qiick\ApiKeys\Notifications\ApiKeyLegacyFormatWarningNotification;
use Qiick\ApiKeys\Testing\FakeLegacyFormatWarningGate;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Testing\FixedRandomSource;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\Tests\Support\FailingForKeyExpiryNotification;
use Qiick\ApiKeys\Tests\Support\FailingForKeyLegacyWarningNotification;
use Qiick\ApiKeys\Tests\Support\QueuedApiKeyNoticeNotification;
use Qiick\ApiKeys\Tests\Support\RecordingRecipientResolver;
use Qiick\ApiKeys\Tests\Support\ScriptedApiKeyRepository;

mutates(NotifyExpiringApiKeysCommand::class);

const COMMAND_NOW = '2026-11-01T00:00:00+00:00';

function commandRecord(string $publicIdSuffix, ?string $expiresAt = '2026-11-05T00:00:00+00:00', int $tokenVersion = 2): InMemoryApiKeyRecord
{
    $record = (new InMemoryApiKeyRecord(
        publicId: '018f0000-0000-7000-8000-0000000000'.$publicIdSuffix,
        keyPrefix: 'tst_test_'.strtoupper(str_pad($publicIdSuffix, 8, 'X')),
        keyHash: 'hash-'.$publicIdSuffix,
        scopes: ['items:read'],
    ))->withTokenVersion($tokenVersion);

    return $expiresAt === null ? $record : $record->withExpiresAt(new DateTimeImmutable($expiresAt));
}

function commandNotifiable(int $key): object
{
    return new class($key)
    {
        use Notifiable;

        public function __construct(private int $key) {}

        public function getKey(): int
        {
            return $this->key;
        }

        public function routeNotificationForMail(): string
        {
            return 'owner'.$this->key.'@example.com';
        }
    };
}

/**
 * Binds the command's collaborators; the legacy warning is off unless a test turns it on.
 */
function bindCommand(ScriptedApiKeyRepository $repository, RecordingRecipientResolver $resolver, LegacyFormatWarningGateContract $gate = new FakeLegacyFormatWarningGate): void
{
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ExpiryRecipientResolverContract::class, $resolver);
    app()->instance(LegacyFormatWarningGateContract::class, $gate);
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable(COMMAND_NOW)));

    config([
        'api-keys.expiry.notice_days' => 7,
        'api-keys.expiry.claim_lease_seconds' => 900,
        'api-keys.expiry.recipients' => ['owner'],
        'api-keys.expiry.notification' => ApiKeyExpiringNotification::class,
        'api-keys.legacy.accept_until' => null,
        'api-keys.legacy.warn_days_before' => 90,
        'api-keys.legacy.warning_notification' => ApiKeyLegacyFormatWarningNotification::class,
    ]);
}

it('refuses a notice window or a lease that is not a whole number in range', function (string $key, mixed $value, string $message): void {
    bindCommand(new ScriptedApiKeyRepository, new RecordingRecipientResolver);
    config([$key => $value]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'negative window' => ['api-keys.expiry.notice_days', -1, 'api-keys.expiry.notice_days must be an integer >= 0.'],
    'window typo' => ['api-keys.expiry.notice_days', 'seven', 'api-keys.expiry.notice_days must be an integer >= 0.'],
    'zero lease' => ['api-keys.expiry.claim_lease_seconds', 0, 'api-keys.expiry.claim_lease_seconds must be an integer >= 1.'],
    'lease typo' => ['api-keys.expiry.claim_lease_seconds', '15min', 'api-keys.expiry.claim_lease_seconds must be an integer >= 1.'],
]);

it('refuses an expiry notification that is not a class', function (mixed $notification): void {
    bindCommand(new ScriptedApiKeyRepository, new RecordingRecipientResolver);
    config(['api-keys.expiry.notification' => $notification]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('api-keys.expiry.notification must be a notification class.')
        ->assertFailed();
})->with(['missing class' => ['App\\Notifications\\Missing'], 'not a string' => [42]]);

it('accepts the smallest window and lease, and looks ahead exactly notice_days', function (): void {
    Notification::fake();
    $repository = new ScriptedApiKeyRepository([commandRecord('a1')]);
    bindCommand($repository, new RecordingRecipientResolver([commandRecord('a1')->publicId() => [commandNotifiable(1)]]));
    config(['api-keys.expiry.notice_days' => 0, 'api-keys.expiry.claim_lease_seconds' => 1]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    expect($repository->expiringUntil?->format(DateTimeInterface::ATOM))->toBe(COMMAND_NOW)
        ->and($repository->claimLeaseSeconds)->toBe([]);

    config(['api-keys.expiry.notice_days' => 7]);
    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    expect($repository->expiringUntil?->format(DateTimeInterface::ATOM))->toBe('2026-11-08T00:00:00+00:00')
        ->and($repository->claimLeaseSeconds)->toBe([1]);
});

it('selects only upcoming expiries and sends UTC timestamps under a non-UTC app timezone', function (): void {
    Notification::fake();
    Event::fake([ApiKeyExpiryNoticeSentEvent::class]);
    $recipient = commandNotifiable(1);
    $organisationId = '018f0000-0000-7000-8000-0000000000a2';
    $upperBound = new DateTimeImmutable('2026-11-08T01:00:00+01:00');
    $upcoming = new InMemoryApiKeyRecord(
        publicId: '018f0000-0000-7000-8000-0000000000a3',
        organisationId: $organisationId,
        expiresAt: $upperBound,
    );
    $records = [
        commandRecord('a1', '2026-10-31T23:59:59Z'),
        commandRecord('a2', COMMAND_NOW),
        $upcoming,
        commandRecord('a4', '2026-11-08T00:00:01Z'),
    ];
    $repository = new ScriptedApiKeyRepository($records);
    $resolver = new RecordingRecipientResolver([$upcoming->publicId() => [$recipient]]);
    bindCommand($repository, $resolver);
    config(['app.timezone' => 'Europe/Berlin']);
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable('2026-11-01T01:00:00+01:00')));

    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    expect($repository->expiringFrom?->format(DateTimeInterface::ATOM))->toBe(COMMAND_NOW)
        ->and($repository->expiringUntil?->format(DateTimeInterface::ATOM))->toBe('2026-11-08T00:00:00+00:00')
        ->and($resolver->requestedRoles)->toHaveCount(1)
        ->and($repository->markedPublicIds)->toBe([$upcoming->publicId()]);
    Notification::assertSentTo($recipient, ApiKeyExpiringNotification::class,
        fn (ApiKeyExpiringNotification $notice): bool => $notice->expiresAt->getTimezone()->getName() === 'UTC');
    Event::assertDispatched(ApiKeyExpiryNoticeSentEvent::class,
        fn (ApiKeyExpiryNoticeSentEvent $event): bool => $event->organisationId === $organisationId
            && $event->expiresAt->format(DateTimeInterface::ATOM) === '2026-11-08T00:00:00+00:00'
            && $event->notifiedAt->format(DateTimeInterface::ATOM) === COMMAND_NOW);
});

it('notifies every eligible key, skipping the others without stopping the run', function (): void {
    Notification::fake();
    Event::fake([ApiKeyExpiryNoticeSentEvent::class]);
    $first = commandNotifiable(1);
    $second = commandNotifiable(2);
    $records = [
        commandRecord('b0', expiresAt: null),   // a product query may return it: skipped
        commandRecord('b1'),                     // no recipient yet: skipped, not claimed
        commandRecord('b2'),                     // another worker holds the claim
        commandRecord('b3'),
        commandRecord('f0'),                     // delivery fails: released, reported
        commandRecord('b4'),
    ];
    $repository = new ScriptedApiKeyRepository($records, lostClaimPublicIds: [$records[2]->publicId()]);
    bindCommand($repository, new RecordingRecipientResolver([
        $records[2]->publicId() => [$first],
        $records[3]->publicId() => [$first],
        $records[4]->publicId() => [$first],
        $records[5]->publicId() => [$second],
    ]));
    config(['api-keys.expiry.notification' => FailingForKeyExpiryNotification::class]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Expiry notice failed for '.FailingForKeyExpiryNotification::FAILING_PUBLIC_ID.': notification_failed (RuntimeException)')
        ->doesntExpectOutputToContain('mail transport down')
        ->expectsOutputToContain('Expiry notices sent: 2')
        ->expectsOutputToContain('Legacy-format warnings sent: 0')
        ->assertSuccessful();

    expect($repository->claimedPublicIds)->toBe([$records[3]->publicId(), $records[4]->publicId(), $records[5]->publicId()])
        ->and($repository->releasedPublicIds)->toBe([$records[4]->publicId()])
        ->and($repository->markedPublicIds)->toBe([$records[3]->publicId(), $records[5]->publicId()]);
    Notification::assertSentTo($first, FailingForKeyExpiryNotification::class);
    Notification::assertSentTo($second, FailingForKeyExpiryNotification::class);
    Event::assertDispatchedTimes(ApiKeyExpiryNoticeSentEvent::class, 2);
});

it('releases the claim and continues the batch when an expiry notification cannot be constructed', function (): void {
    Notification::fake();
    Event::fake([ApiKeyExpiryNoticeSentEvent::class]);
    $failed = commandRecord('b1');
    $sent = commandRecord('b2');
    $notificationClass = (new class($sent->publicId(), new DateTimeImmutable(COMMAND_NOW)) extends ApiKeyExpiringNotification
    {
        public function __construct(string $apiKeyId, DateTimeImmutable $expiresAt)
        {
            if (str_ends_with($apiKeyId, 'b1')) {
                throw new RuntimeException('Template lookup failed.');
            }

            parent::__construct($apiKeyId, $expiresAt);
        }
    })::class;

    $recipient = commandNotifiable(1);
    $repository = new ScriptedApiKeyRepository([$failed, $sent]);
    bindCommand($repository, new RecordingRecipientResolver([
        $failed->publicId() => [$recipient],
        $sent->publicId() => [$recipient],
    ]));
    config(['api-keys.expiry.notification' => $notificationClass]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('notification_failed (RuntimeException)')
        ->doesntExpectOutputToContain('Template lookup failed.')
        ->assertSuccessful();

    expect($repository->releasedPublicIds)->toBe([$failed->publicId()])
        ->and($repository->markedPublicIds)->toBe([$sent->publicId()]);
    Notification::assertSentTo($recipient, $notificationClass);
    Event::assertDispatchedTimes(ApiKeyExpiryNoticeSentEvent::class, 1);
});

it('asks the resolver for the configured roles in order', function (array $configured, array $expectedRoles): void {
    $resolver = new RecordingRecipientResolver;
    bindCommand(new ScriptedApiKeyRepository([commandRecord('c1')]), $resolver);
    config(['api-keys.expiry.recipients' => $configured]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    expect($resolver->requestedRoles)->toBe([$expectedRoles]);
})->with([
    'custom roles' => [['organisation', 'owner'], [ExpiryRecipientEnum::Organisation, ExpiryRecipientEnum::Owner]],
    'explicitly empty' => [[], []],
]);

it('fails the command after recipients configuration changes to an invalid value', function (mixed $configured): void {
    bindCommand(new ScriptedApiKeyRepository([commandRecord('c1')]), new RecordingRecipientResolver);
    config(['api-keys.expiry.recipients' => $configured]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('api-keys.expiry.recipients')
        ->assertFailed();
})->with([[['organisation', 5, 'bogus', 'owner']], ['owner']]);

/**
 * Turns the legacy warning on with a cut-off on 2026-12-01 and a 30-day window.
 */
function enableLegacyWarning(string $acceptUntil = '2026-12-01T00:00:00Z'): void
{
    config([
        'api-keys.legacy.accept_until' => $acceptUntil,
        'api-keys.legacy.warn_days_before' => 30,
    ]);
}

it('keeps a notice retryable when its queue cannot accept the job', function (bool $isLegacyWarning, string $failureLabel): void {
    $record = commandRecord('d1', tokenVersion: $isLegacyWarning ? 0 : 2);
    $laterRecord = commandRecord('d2', tokenVersion: $record->tokenVersion());
    $repository = $isLegacyWarning
        ? new ScriptedApiKeyRepository(activeLegacy: [$record, $laterRecord])
        : new ScriptedApiKeyRepository(expiring: [$record, $laterRecord]);
    $resolver = new RecordingRecipientResolver([
        $record->publicId() => [commandNotifiable(1)],
        $laterRecord->publicId() => [commandNotifiable(2)],
    ]);
    $gate = new FakeLegacyFormatWarningGate;
    bindCommand($repository, $resolver, $gate);
    enableLegacyWarning();
    config([
        'api-keys.expiry.notification' => QueuedApiKeyNoticeNotification::class,
        'api-keys.legacy.warning_notification' => QueuedApiKeyNoticeNotification::class,
    ]);

    $bus = Mockery::mock(BusDispatcher::class);
    $bus->expects('dispatch')->twice()->andThrow(new RuntimeException('Queue transport unavailable.'));
    app()->instance(BusDispatcher::class, $bus);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutput($failureLabel.' failed for '.$record->publicId().': notification_failed (RuntimeException)')
        ->expectsOutput($failureLabel.' failed for '.$laterRecord->publicId().': notification_failed (RuntimeException)')
        ->doesntExpectOutputToContain('Queue transport unavailable.')
        ->assertFailed();

    $key = LegacyCutoffService::warningKey($record->publicId(), new DateTimeImmutable('2026-12-01T00:00:00Z'));
    expect($repository->claimedPublicIds)->toBe([])
        ->and($repository->markedPublicIds)->toBe([])
        ->and($gate->claim($key, 900))->not->toBeNull();
})->with([
    'expiry notice' => [false, 'Expiry notice'],
    'legacy warning' => [true, 'Legacy-format warning'],
]);

it('warns every active legacy key inside the window, skipping the others without stopping the run', function (): void {
    Notification::fake();
    Event::fake([ApiKeyLegacyFormatWarningSentEvent::class]);
    $first = commandNotifiable(1);
    $legacy = [
        commandRecord('d1', tokenVersion: 0),     // no recipient: skipped
        commandRecord('d2', tokenVersion: 0),     // already warned: skipped
        commandRecord('d3', tokenVersion: 0),
        commandRecord('f0', tokenVersion: 0),     // delivery fails: released, reported
        commandRecord('d4', tokenVersion: 0),
    ];
    $gate = new FakeLegacyFormatWarningGate;
    $gate->sentKeys['api-keys:v1:legacy-format-warning:'.$legacy[1]->publicId().':2026-12-01T00:00:00+00:00'] = true;
    $recipients = array_fill_keys(array_map(fn ($record) => $record->publicId(), array_slice($legacy, 1)), [$first]);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: $legacy), new RecordingRecipientResolver($recipients), $gate);
    enableLegacyWarning();
    config(['api-keys.legacy.warning_notification' => FailingForKeyLegacyWarningNotification::class]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Legacy-format warning failed for '.FailingForKeyLegacyWarningNotification::FAILING_PUBLIC_ID.': notification_failed (RuntimeException)')
        ->doesntExpectOutputToContain('mail transport down')
        ->expectsOutputToContain('Legacy-format warnings sent: 2')
        ->assertSuccessful();

    expect(array_keys($gate->sentKeys))->toBe([
        'api-keys:v1:legacy-format-warning:'.$legacy[1]->publicId().':2026-12-01T00:00:00+00:00',
        'api-keys:v1:legacy-format-warning:'.$legacy[2]->publicId().':2026-12-01T00:00:00+00:00',
        'api-keys:v1:legacy-format-warning:'.$legacy[4]->publicId().':2026-12-01T00:00:00+00:00',
    ])
        ->and($gate->leaseOwnersByKey)->toBe([]);
    Event::assertDispatchedTimes(ApiKeyLegacyFormatWarningSentEvent::class, 2);
});

it('keeps notifying the other keys when recording or releasing one notice fails', function (): void {
    Event::fake([ApiKeyExpiryNoticeSentEvent::class]);
    Notification::fake();
    $unrecorded = commandRecord('a1');
    $unreleased = commandRecord('f0');
    $healthy = commandRecord('a2');
    $records = [$unrecorded, $unreleased, $healthy];
    $repository = new ScriptedApiKeyRepository($records, failingWritePublicIds: [$unrecorded->publicId(), $unreleased->publicId()]);
    bindCommand($repository, new RecordingRecipientResolver(array_fill_keys(array_map(fn ($record) => $record->publicId(), $records), [commandNotifiable(1)])));
    config(['api-keys.expiry.notification' => FailingForKeyExpiryNotification::class]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutput('Expiry notice for '.$unrecorded->publicId().' was sent, but recording it failed and it may be sent again: recording_failed (RuntimeException)')
        ->expectsOutput('Expiry notice failed for '.$unreleased->publicId().': notification_failed (RuntimeException)')
        ->expectsOutput('The claim for '.$unreleased->publicId().' could not be released and lapses with its lease: release_failed (RuntimeException)')
        ->doesntExpectOutputToContain('database is locked')
        ->expectsOutputToContain('Expiry notices sent: 1')
        ->assertSuccessful();

    expect($repository->markedPublicIds)->toBe([$healthy->publicId()]);
    Event::assertDispatchedTimes(ApiKeyExpiryNoticeSentEvent::class, 1);
});

it('exits non-zero when no sent notice could be recorded', function (): void {
    Notification::fake();
    $record = commandRecord('a1');
    bindCommand(
        new ScriptedApiKeyRepository([$record], failingWritePublicIds: [$record->publicId()]),
        new RecordingRecipientResolver([$record->publicId() => [commandNotifiable(1)]]),
    );

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Expiry notices sent: 0')
        ->assertFailed();
});

it('counts a recorded notice as sent and continues when a listener for it throws', function (bool $isLegacyWarning, string $eventClass, string $summary): void {
    Notification::fake();
    $records = [commandRecord('d1', tokenVersion: $isLegacyWarning ? 0 : 2), commandRecord('d2', tokenVersion: $isLegacyWarning ? 0 : 2)];
    $repository = $isLegacyWarning ? new ScriptedApiKeyRepository(activeLegacy: $records) : new ScriptedApiKeyRepository($records);
    $gate = new FakeLegacyFormatWarningGate;
    bindCommand($repository, new RecordingRecipientResolver(array_fill_keys(array_map(fn ($record) => $record->publicId(), $records), [commandNotifiable(1)])), $gate);
    enableLegacyWarning();
    Event::listen($eventClass, fn () => throw new RuntimeException('audit log is locked'));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutput('A listener for the sent notice of '.$records[0]->publicId().' failed: listener_failed (RuntimeException)')
        ->expectsOutput('A listener for the sent notice of '.$records[1]->publicId().' failed: listener_failed (RuntimeException)')
        ->doesntExpectOutputToContain('recording_failed')
        ->doesntExpectOutputToContain('audit log is locked')
        ->expectsOutputToContain($summary)
        ->assertSuccessful();

    expect($isLegacyWarning ? $gate->sentKeys : $repository->markedPublicIds)->toHaveCount(2);
})->with([
    'expiry notice' => [false, ApiKeyExpiryNoticeSentEvent::class, 'Expiry notices sent: 2'],
    'legacy warning' => [true, ApiKeyLegacyFormatWarningSentEvent::class, 'Legacy-format warnings sent: 2'],
]);

it('exits non-zero when no sent legacy warning could be recorded', function (): void {
    Notification::fake();
    $record = commandRecord('d1', tokenVersion: 0);
    $gate = Mockery::mock(LegacyFormatWarningGateContract::class);
    $gate->allows('claim')->andReturn('owner');
    $gate->allows('markSent')->andThrow(new RuntimeException('database is locked'));
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$record]), new RecordingRecipientResolver([$record->publicId() => [commandNotifiable(1)]]), $gate);
    enableLegacyWarning();

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Legacy-format warnings sent: 0')
        ->assertFailed();
});

it('keeps warning the other legacy keys when the warning gate fails for one', function (string $notificationClass, string $expected): void {
    Notification::fake();
    Bus::fake();
    $failing = commandRecord('f0', tokenVersion: 0);
    $healthy = commandRecord('d2', tokenVersion: 0);
    $gate = Mockery::mock(LegacyFormatWarningGateContract::class);
    $gate->allows('claim')->andReturnUsing(fn (string $key): string => $key);
    $failOnce = fn (string $key) => str_contains($key, $failing->publicId()) ? throw new RuntimeException('database is locked') : null;
    $gate->allows('release')->andReturnUsing($failOnce);
    $gate->allows('markSent')->andReturnUsing($failOnce);
    bindCommand(
        new ScriptedApiKeyRepository(activeLegacy: [$failing, $healthy]),
        new RecordingRecipientResolver([$failing->publicId() => [commandNotifiable(1)], $healthy->publicId() => [commandNotifiable(2)]]),
        $gate,
    );
    enableLegacyWarning();
    config(['api-keys.legacy.warning_notification' => $notificationClass, 'queue.default' => 'database']);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutput(sprintf($expected, $failing->publicId()))
        ->doesntExpectOutputToContain('database is locked')
        ->expectsOutputToContain($notificationClass === QueuedApiKeyNoticeNotification::class ? 'Legacy-format warnings queued: 1' : 'Legacy-format warnings sent: 1')
        ->assertSuccessful();
})->with([
    'mark after a send' => [ApiKeyLegacyFormatWarningNotification::class, 'Legacy-format warning for %s was sent, but recording it failed and it may be sent again: recording_failed (RuntimeException)'],
    'release after a failed send' => [FailingForKeyLegacyWarningNotification::class, 'The claim for %s could not be released and lapses with its lease: release_failed (RuntimeException)'],
    'release before queueing' => [QueuedApiKeyNoticeNotification::class, 'Legacy-format warning failed for %s: notification_failed (RuntimeException)'],
]);

it('warns from the first second of the window until just before the cut-off', function (string $now, int $expectedWarnings): void {
    Notification::fake();
    $legacy = commandRecord('e1', tokenVersion: 0);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$legacy]), new RecordingRecipientResolver([$legacy->publicId() => [commandNotifiable(1)]]));
    enableLegacyWarning();
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable($now)));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain("Legacy-format warnings sent: {$expectedWarnings}")
        ->assertSuccessful();
})->with([
    'a second before the window' => ['2026-10-31T23:59:59+00:00', 0],
    'the first second of the window' => ['2026-11-01T00:00:00+00:00', 1],
    'the last second' => ['2026-11-30T23:59:59+00:00', 1],
    'at the cut-off' => ['2026-12-01T00:00:00+00:00', 0],
]);

it('sends no legacy warning when the window is zero days', function (): void {
    Notification::fake();
    $legacy = commandRecord('e2', tokenVersion: 0);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$legacy]), new RecordingRecipientResolver([$legacy->publicId() => [commandNotifiable(1)]]));
    enableLegacyWarning();
    config(['api-keys.legacy.warn_days_before' => '0']);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Legacy-format warnings sent: 0')
        ->assertSuccessful();
});

it('refuses a warning window changed after boot to something other than a whole number', function (mixed $warnDays): void {
    $legacy = commandRecord('e4', tokenVersion: 0);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$legacy]), new RecordingRecipientResolver([$legacy->publicId() => [commandNotifiable(1)]]));
    enableLegacyWarning();
    config(['api-keys.legacy.warn_days_before' => $warnDays]);

    expect(fn () => $this->artisan(NotifyExpiringApiKeysCommand::class)->run())
        ->toThrow(InvalidArgumentException::class, 'api-keys.legacy.warn_days_before must be a whole number >= 0.');
})->with(['negative' => [-1], 'typo' => ['ninety']]);

it('reports a legacy warning notification that is not a class, after sending the expiry notices', function (mixed $notification): void {
    Notification::fake();
    $legacy = commandRecord('e3', tokenVersion: 0);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$legacy]), new RecordingRecipientResolver([$legacy->publicId() => [commandNotifiable(1)]]));
    enableLegacyWarning();
    config(['api-keys.legacy.warning_notification' => $notification]);

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('api-keys.legacy.warning_notification must be a notification class.')
        ->doesntExpectOutputToContain('Legacy-format warning failed')
        ->expectsOutputToContain('Legacy-format warnings sent: 0')
        ->assertSuccessful();
})->with(['missing class' => ['App\\Notifications\\Missing'], 'not a string' => [42]]);

it('notifies every recipient a resolver yields, even under repeated keys', function (): void {
    Notification::fake();
    $first = commandNotifiable(1);
    $second = commandNotifiable(2);
    $expiring = commandRecord('g1');
    $legacy = commandRecord('g2', tokenVersion: 0);
    bindCommand(
        new ScriptedApiKeyRepository([$expiring], [$legacy]),
        new RecordingRecipientResolver([$expiring->publicId() => [$first, $second], $legacy->publicId() => [$first, $second]], isYieldedOneByOne: true),
    );
    enableLegacyWarning();

    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    Notification::assertSentTo($second, ApiKeyExpiringNotification::class);
    Notification::assertSentTo($first, ApiKeyExpiringNotification::class);
    Notification::assertSentTo($second, ApiKeyLegacyFormatWarningNotification::class);
    Notification::assertSentTo($first, ApiKeyLegacyFormatWarningNotification::class);
});

it('warns with a one-day window from exactly one day before the cut-off', function (string $now, int $expectedWarnings): void {
    Notification::fake();
    $legacy = commandRecord('g3', tokenVersion: 0);
    bindCommand(new ScriptedApiKeyRepository(activeLegacy: [$legacy]), new RecordingRecipientResolver([$legacy->publicId() => [commandNotifiable(1)]]));
    enableLegacyWarning();
    config(['api-keys.legacy.warn_days_before' => '1']);
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable($now)));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain("Legacy-format warnings sent: {$expectedWarnings}")
        ->assertSuccessful();
})->with([
    'a second before' => ['2026-11-29T23:59:59+00:00', 0],
    'one day before' => ['2026-11-30T00:00:00+00:00', 1],
]);

it('runs on a config published before the nested expiry and legacy keys existed', function (): void {
    Notification::fake();
    $record = commandRecord('h1');
    bindCommand(new ScriptedApiKeyRepository([$record]), new RecordingRecipientResolver([$record->publicId() => [commandNotifiable(1)]]));
    config(['api-keys.expiry' => ['notice_days' => 7], 'api-keys.legacy' => []]);
    app()->getProvider(ApiKeysServiceProvider::class)->register();
    app()->instance(ClockContract::class, new FixedClock(new DateTimeImmutable(COMMAND_NOW)));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Expiry notices sent: 1')
        ->assertSuccessful();
});

it('claims every notice with its own fresh token and marks or releases with that same token', function (): void {
    Notification::fake();
    $notifiable = commandNotifiable(1);
    $records = [commandRecord('c1'), commandRecord('f0'), commandRecord('c2')];
    $repository = new ScriptedApiKeyRepository($records);
    bindCommand($repository, new RecordingRecipientResolver([
        $records[0]->publicId() => [$notifiable],
        $records[1]->publicId() => [$notifiable],
        $records[2]->publicId() => [$notifiable],
    ]));
    // The f0 key's delivery fails, so its claim is released.
    config(['api-keys.expiry.notification' => FailingForKeyExpiryNotification::class]);
    app()->instance(RandomSourceContract::class, new FixedRandomSource('0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ'));

    $this->artisan(NotifyExpiringApiKeysCommand::class)->assertSuccessful();

    $tokens = [bin2hex('0123456789abcdef'), bin2hex('ghijklmnopqrstuv'), bin2hex('wxyzABCDEFGHIJKL')];

    expect($repository->claimTokenCalls)->toBe([
        'claim:'.$records[0]->publicId().':'.$tokens[0],
        'mark:'.$records[0]->publicId().':'.$tokens[0],
        'claim:'.$records[1]->publicId().':'.$tokens[1],
        'release:'.$records[1]->publicId().':'.$tokens[1],
        'claim:'.$records[2]->publicId().':'.$tokens[2],
        'mark:'.$records[2]->publicId().':'.$tokens[2],
    ]);
});

it('warns when a sent notice could not be marked because its claim was taken or its expiry changed', function (): void {
    Notification::fake();
    Event::fake([ApiKeyExpiryNoticeSentEvent::class]);
    $record = commandRecord('c3');
    $repository = new ScriptedApiKeyRepository([$record], lostMarkPublicIds: [$record->publicId()]);
    bindCommand($repository, new RecordingRecipientResolver([$record->publicId() => [commandNotifiable(1)]]));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('Expiry notice for '.$record->publicId().' was sent, but its claim was taken by another run or the key\'s expiry changed: not marked as notified.')
        ->expectsOutputToContain('Expiry notices sent: 1')
        ->assertSuccessful();

    Event::assertDispatched(ApiKeyExpiryNoticeSentEvent::class);
});

it('warns when it could claim none of the notices it tried, which a bound format mismatch would cause', function (): void {
    Notification::fake();
    $records = [commandRecord('d1'), commandRecord('d2')];
    $repository = new ScriptedApiKeyRepository($records, lostClaimPublicIds: [$records[0]->publicId(), $records[1]->publicId()]);
    bindCommand($repository, new RecordingRecipientResolver([
        $records[0]->publicId() => [commandNotifiable(1)],
        $records[1]->publicId() => [commandNotifiable(2)],
    ]));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->expectsOutputToContain('None of the 2 expiry notices could be claimed. Keys may have been revoked, rotated, or claimed by another run. Check the expires_at binding format and time zone (see ExpiryNoticeClaimSqlService::expiryWindow()).')
        ->assertSuccessful();
});

it('does not warn when some claims were won', function (): void {
    Notification::fake();
    $records = [commandRecord('d3'), commandRecord('d4')];
    $repository = new ScriptedApiKeyRepository($records, lostClaimPublicIds: [$records[0]->publicId()]);
    bindCommand($repository, new RecordingRecipientResolver([
        $records[0]->publicId() => [commandNotifiable(1)],
        $records[1]->publicId() => [commandNotifiable(2)],
    ]));

    $this->artisan(NotifyExpiringApiKeysCommand::class)
        ->doesntExpectOutputToContain('could be claimed')
        ->assertSuccessful();
});
