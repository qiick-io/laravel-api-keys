<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;
use Qiick\ApiKeys\Events\ApiKeyExpiryNoticeSentEvent;
use Qiick\ApiKeys\Events\ApiKeyLegacyFormatWarningSentEvent;
use Qiick\ApiKeys\Jobs\DeliverApiKeyNoticeJob;
use Qiick\ApiKeys\LegacyCutoffService;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\FakeExpiryRecipientResolver;
use Qiick\ApiKeys\Testing\FixedClock;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Qiick\ApiKeys\Tests\Support\QueuedApiKeyNoticeNotification;

mutates(DeliverApiKeyNoticeJob::class);

it('sends queueable notices through the notification fake and reports them as sent on a sync connection', function (): void {
    Notification::fake();
    $now = new DateTimeImmutable('2026-11-01T00:00:00Z');
    $deadline = $now->modify('+3 days');
    $expiring = new InMemoryApiKeyRecord(publicId: '018f0000-0000-7000-8000-0000000000a1', expiresAt: $deadline);
    $legacy = (new InMemoryApiKeyRecord(publicId: '018f0000-0000-7000-8000-0000000000a2'))->withTokenVersion(0);
    $recipient = new class
    {
        use Notifiable;

        public function getKey(): int
        {
            return 1;
        }
    };

    $repository = new FakeApiKeyRepository([$expiring, $legacy], $now);
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ClockContract::class, new FixedClock($now));
    app()->instance(ExpiryRecipientResolverContract::class, new FakeExpiryRecipientResolver([$recipient]));
    config([
        'cache.default' => 'array',
        'queue.default' => 'inline-notices',
        'queue.connections.inline-notices' => ['driver' => 'sync'],
        'api-keys.expiry.notification' => QueuedApiKeyNoticeNotification::class,
        'api-keys.legacy.warning_notification' => QueuedApiKeyNoticeNotification::class,
        'api-keys.legacy.accept_until' => $deadline->format(DateTimeInterface::ATOM),
    ]);

    expect(Artisan::call('api-keys:notify-expiring'))->toBe(0);

    Notification::assertSentToTimes($recipient, QueuedApiKeyNoticeNotification::class, 2);
    expect(Artisan::output())->toContain('Expiry notices sent: 1', 'Legacy-format warnings sent: 1')
        ->not->toContain('notification_failed', 'notices queued: 1', 'warnings queued: 1')
        ->and($repository->findByPublicId($expiring->publicId())?->expiryNotifiedAt())->not->toBeNull()
        ->and(cache()->has(LegacyCutoffService::warningKey($legacy->publicId(), $deadline)))->toBeTrue();
});

it('reports zero sent when a queued sync notice could not acquire its claim', function (bool $shouldDispatchAfterCommit): void {
    Notification::fake();
    $now = new DateTimeImmutable('2026-11-01T00:00:00Z');
    $record = new InMemoryApiKeyRecord(expiresAt: $now->modify('+3 days'));
    $repository = new FakeApiKeyRepository([$record], $now);
    expect($repository->claimExpiryNotice($record, $now, 900, str_repeat('a', 32)))->toBeTrue();
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ClockContract::class, new FixedClock($now));
    app()->instance(ExpiryRecipientResolverContract::class, new FakeExpiryRecipientResolver([new stdClass]));
    config([
        'queue.default' => 'inline-notices',
        'queue.connections.inline-notices' => ['driver' => 'sync', 'after_commit' => $shouldDispatchAfterCommit],
        'api-keys.expiry.notification' => QueuedApiKeyNoticeNotification::class,
    ]);

    expect(Artisan::call('api-keys:notify-expiring'))->toBe(0)
        ->and(Artisan::output())->toContain('Expiry notices sent: 0', 'Expiry notices queued: 0')
        ->not->toContain('notification_failed');
    Notification::assertNothingSent();
})->with([false, true]);

it('reports a sync notice deferred by an open transaction as queued until commit', function (): void {
    Notification::fake();
    $now = new DateTimeImmutable('2026-11-01T00:00:00Z');
    $record = new InMemoryApiKeyRecord(expiresAt: $now->modify('+3 days'));
    $repository = new FakeApiKeyRepository([$record], $now);
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ClockContract::class, new FixedClock($now));
    $recipient = new class
    {
        use Notifiable;

        public function getKey(): int
        {
            return 1;
        }
    };
    app()->instance(ExpiryRecipientResolverContract::class, new FakeExpiryRecipientResolver([$recipient]));
    config([
        'queue.default' => 'inline-notices',
        'queue.connections.inline-notices' => ['driver' => 'sync', 'after_commit' => true],
        'api-keys.expiry.notification' => QueuedApiKeyNoticeNotification::class,
    ]);

    DB::transaction(function (): void {
        expect(Artisan::call('api-keys:notify-expiring'))->toBe(0)
            ->and(Artisan::output())->toContain('Expiry notices sent: 0', 'Expiry notices queued: 1');
        Notification::assertNothingSent();
    });

    expect($repository->findByPublicId($record->publicId())?->expiryNotifiedAt())->toEqual($now);
});

it('retries an exhausted queued notice on a later run and deduplicates jobs after delivery', function (bool $isLegacyWarning, string $sentEvent): void {
    config([
        'cache.default' => 'array',
        'database.connections.notice_queue' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'notice_queue',
        'queue.failed.driver' => 'null',
        'api-keys.expiry.notification' => QueuedApiKeyNoticeNotification::class,
        'api-keys.legacy.warning_notification' => QueuedApiKeyNoticeNotification::class,
    ]);

    Schema::connection('notice_queue')->create('jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    $now = new DateTimeImmutable('2026-11-01T00:00:00Z');
    $deadline = $now->modify('+3 days');
    $publicId = '018f0000-0000-7000-8000-0000000000a1';
    $record = new InMemoryApiKeyRecord(publicId: $publicId);

    if ($isLegacyWarning) {
        $record = $record->withTokenVersion(0);
        config(['api-keys.legacy.accept_until' => $deadline->format(DateTimeInterface::ATOM)]);
    } else {
        $record = $record->withExpiresAt($deadline);
    }

    $repository = new FakeApiKeyRepository([$record], $now);
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    app()->instance(ClockContract::class, new FixedClock($now));
    $resolver = Mockery::mock(ExpiryRecipientResolverContract::class);
    $resolver->allows('recipientsFor')->andReturnUsing(static function (): iterable {
        yield 'recipient' => new stdClass;
        yield 'recipient' => new stdClass;
    });
    app()->instance(ExpiryRecipientResolverContract::class, $resolver);

    $channel = new class
    {
        public int $attempts = 0;

        public bool $isUnavailable = true;

        public function send(object $recipient, LaravelNotification $notification): void
        {
            $this->attempts++;

            if ($this->isUnavailable) {
                throw new RuntimeException('Test transport unavailable.');
            }
        }
    };

    Notification::extend('api-key-notice-test', static fn () => $channel);
    Event::fake([JobFailed::class, $sentEvent]);
    $warningKey = LegacyCutoffService::warningKey($publicId, $deadline);
    $isMarked = static fn (): bool => $isLegacyWarning
        ? cache()->has($warningKey)
        : $repository->findByPublicId($publicId)?->expiryNotifiedAt() !== null;

    $summary = $isLegacyWarning ? 'Legacy-format warnings queued' : 'Expiry notices queued';
    $sentSummary = $isLegacyWarning ? 'Legacy-format warnings sent: 0' : 'Expiry notices sent: 0';
    $this->artisan('api-keys:notify-expiring')->doesntExpectOutputToContain('None of the')->assertSuccessful();
    expect(Queue::size())->toBe(1)->and($isMarked())->toBeFalse();
    Event::assertNotDispatched($sentEvent);

    $work = function (): void {
        $this->artisan('queue:work', ['--once' => true, '--tries' => 2, '--sleep' => 0])->assertSuccessful();
    };
    $work();
    Event::assertNotDispatched(JobFailed::class);
    $work();

    Event::assertDispatchedTimes(JobFailed::class, 1);
    Event::assertNotDispatched($sentEvent);
    expect($channel->attempts)->toBe(2)->and($isMarked())->toBeFalse()->and(Queue::size())->toBe(0);

    $channel->isUnavailable = false;
    $this->artisan('api-keys:notify-expiring')
        ->expectsOutput($sentSummary)
        ->expectsOutputToContain($summary.': 1')
        ->assertSuccessful();
    $this->artisan('api-keys:notify-expiring')->assertSuccessful();
    expect(Queue::size())->toBe(2);

    $work();
    $work();

    Event::assertDispatchedTimes($sentEvent, 1);
    expect($isMarked())->toBeTrue()->and($channel->attempts)->toBe(4)->and(Queue::size())->toBe(0);

    $this->artisan('api-keys:notify-expiring')->expectsOutputToContain($summary.': 0')->assertSuccessful();
    expect(Queue::size())->toBe(0)->and($channel->attempts)->toBe(4);
})->with([
    'expiry notice' => [false, ApiKeyExpiryNoticeSentEvent::class],
    'legacy warning' => [true, ApiKeyLegacyFormatWarningSentEvent::class],
]);

it('skips queued notices whose eligibility changed before the worker ran', function (string $change): void {
    $deadline = new DateTimeImmutable('2026-11-04T00:00:00Z');
    $publicId = '018f0000-0000-7000-8000-0000000000a1';
    $now = $change === 'deadline elapsed' ? $deadline : $deadline->modify('-1 day');
    $isLegacyWarning = in_array($change, ['converted key', 'changed cut-off'], true);
    $record = (new InMemoryApiKeyRecord(publicId: $publicId))->withExpiresAt($deadline);
    $records = match ($change) {
        'deleted key' => [],
        'revoked key' => [$record->withRevokedAt($now)],
        'OAuth grant' => [$record->withCredentialKind(CredentialKindEnum::OauthGrant)],
        'changed expiry' => [$record->withExpiresAt($deadline->modify('+1 day'))],
        'changed cut-off' => [$record->withTokenVersion(0)],
        default => [$record],
    };

    $repository = new FakeApiKeyRepository($records, $now);
    app()->instance(ApiKeyRepositoryContract::class, $repository);
    $clock = new FixedClock($now);
    app()->instance(ClockContract::class, $clock);
    $resolver = new FakeExpiryRecipientResolver(
        $change === 'missing recipients' ? [] : [new stdClass],
    );

    if ($change === 'deadline elapsed' || $change === 'deadline reached during recipient lookup') {
        $resolver = Mockery::mock(ExpiryRecipientResolverContract::class);

        if ($change === 'deadline elapsed') {
            $resolver->shouldNotReceive('recipientsFor');
        } else {
            $resolver->expects('recipientsFor')->andReturnUsing(function () use ($clock, $deadline): array {
                $clock->set($deadline);

                return [new stdClass];
            });
        }
    }

    app()->instance(ExpiryRecipientResolverContract::class, $resolver);
    config(['api-keys.legacy.accept_until' => ($change === 'changed cut-off' ? $deadline->modify('+1 day') : $deadline)->format(DateTimeInterface::ATOM)]);
    Event::fake([ApiKeyExpiryNoticeSentEvent::class, ApiKeyLegacyFormatWarningSentEvent::class]);

    $manager = Mockery::mock(ChannelManager::class);
    $manager->shouldNotReceive('sendNow');

    (new DeliverApiKeyNoticeJob(
        new QueuedApiKeyNoticeNotification($publicId, $deadline),
        $publicId,
        $deadline,
        [ExpiryRecipientEnum::Owner],
        900,
        $isLegacyWarning,
    ))->handle($manager);

    Event::assertNotDispatched(ApiKeyExpiryNoticeSentEvent::class);
    Event::assertNotDispatched(ApiKeyLegacyFormatWarningSentEvent::class);
})->with([
    'deleted key',
    'revoked key',
    'OAuth grant',
    'deadline elapsed',
    'deadline reached during recipient lookup',
    'changed expiry',
    'converted key',
    'changed cut-off',
    'missing recipients',
]);

it('uses the notification-wide queue settings for the delivery job', function (int|array $delay, ?int $expectedDelay): void {
    $deadline = new DateTimeImmutable('2026-11-04T00:00:00Z');
    $publicId = '018f0000-0000-7000-8000-0000000000a1';
    $middleware = new stdClass;
    $notification = (new QueuedApiKeyNoticeNotification($publicId, $deadline))
        ->onConnection('database')
        ->onQueue('notices')
        ->delay($delay)
        ->through([$middleware]);

    $job = new DeliverApiKeyNoticeJob($notification, $publicId, $deadline, [ExpiryRecipientEnum::Owner], 900, false);

    expect($job->connection)->toBe('database')
        ->and($job->queue)->toBe('notices')
        ->and($job->delay)->toBe($expectedDelay)
        ->and($job->middleware)->toBe([$middleware]);
})->with([
    'shared delay' => [60, 60],
    'channel-specific delays do not delay the whole notice' => [['mail' => 60], null],
]);
