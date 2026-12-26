<?php

declare(strict_types=1);

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification;
use Qiick\ApiKeys\Notifications\ApiKeyLegacyFormatWarningNotification;
use Qiick\ApiKeys\Notifications\ApiKeyNoticeNotification;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;

mutates(ApiKeyExpiringNotification::class);
mutates(ApiKeyLegacyFormatWarningNotification::class);
mutates(ApiKeyNoticeNotification::class);

function notifiedRecord(string $name = '', ?int $ownerIdentifier = 1): InMemoryApiKeyRecord
{
    $record = (new InMemoryApiKeyRecord(
        publicId: '018f0000-0000-7000-8000-0000000000a1',
        keyPrefix: 'tst_live_ABCDEFGH',
        keyHash: 'test-digest-not-in-payload',
        name: $name,
        description: 'Do not use this as a display name',
        scopes: ['items:read'],
        ownerIdentifier: $ownerIdentifier,
    ))->withTokenVersion(0);
    app()->instance(ApiKeyRepositoryContract::class, new FakeApiKeyRepository([$record]));

    return $record;
}

it('sends the expiry notice by mail and to the database, naming the key and the instant', function (): void {
    $notification = new ApiKeyExpiringNotification(notifiedRecord()->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00'));
    $mail = $notification->toMail(new stdClass);

    expect($notification->via(new stdClass))->toBe(['mail', 'database'])
        ->and($mail)->toBeInstanceOf(MailMessage::class)
        ->and($mail->subject)->toBe('API key expiring soon')
        ->and($mail->introLines)->toBe([
            'An API key is approaching its expiry.',
            'Prefix: tst_live_ABCDEFGH',
            'Expires at: 2027-01-01T00:00:00+00:00',
        ])
        ->and($notification->toArray(new stdClass))->toBe([
            'api_key_id' => '018f0000-0000-7000-8000-0000000000a1',
            'key_prefix' => 'tst_live_ABCDEFGH',
            'expires_at' => '2027-01-01T00:00:00+00:00',
        ]);
});

it('sends the legacy-format warning by mail and to the database, with the cut-off and the version', function (): void {
    $notification = new ApiKeyLegacyFormatWarningNotification(notifiedRecord('Legacy CI key')->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00'));
    $mail = $notification->toMail(new stdClass);

    expect($notification->via(new stdClass))->toBe(['mail', 'database'])
        ->and($mail->subject)->toBe('Legacy API key format ends soon')
        ->and($mail->introLines)->toBe([
            'An API key still uses a legacy token format.',
            'Key name (free text): Legacy CI key',
            'Prefix: tst_live_ABCDEFGH',
            'Legacy acceptance ends at: 2027-01-01T00:00:00+00:00',
            'Rotate the key before that instant so the grace window covers clients.',
        ])
        ->and($notification->toArray(new stdClass))->toBe([
            'api_key_id' => '018f0000-0000-7000-8000-0000000000a1',
            'key_prefix' => 'tst_live_ABCDEFGH',
            'accept_until' => '2027-01-01T00:00:00+00:00',
            'token_version' => 0,
        ]);
});

it('labels the expiry mail display name as free text regardless of ownership', function (?int $ownerIdentifier): void {
    $record = notifiedRecord('CI deploy key', ownerIdentifier: $ownerIdentifier);
    $mail = (new ApiKeyExpiringNotification($record->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00')))->toMail(new stdClass);

    expect($mail->introLines)->toBe([
        'An API key is approaching its expiry.',
        'Key name (free text): CI deploy key',
        'Prefix: tst_live_ABCDEFGH',
        'Expires at: 2027-01-01T00:00:00+00:00',
    ]);
})->with(['owner differs from issuer' => 2, 'ownerless key' => null]);

it('leaves the name out of the expiry mail when the display name is empty or invalid UTF-8', function (string $name): void {
    $record = notifiedRecord($name);
    $mail = (new ApiKeyExpiringNotification($record->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00')))->toMail(new stdClass);

    expect($mail->introLines)->toBe([
        'An API key is approaching its expiry.',
        'Prefix: tst_live_ABCDEFGH',
        'Expires at: 2027-01-01T00:00:00+00:00',
    ]);
})->with(['empty' => '', 'invalid UTF-8' => "bad\xFF"]);

it('shows the name as literal text, so it cannot add a link or a heading to the mail', function (): void {
    $record = notifiedRecord("[Renew now](https://evil.example)\n# Urgent");
    $mail = (new ApiKeyExpiringNotification($record->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00')))->toMail(new stdClass);
    $html = view($mail->view['html'], $mail->data())->render();

    expect($mail->introLines[1])->toBe('Key name (free text): [Renew now](https://evil.example) # Urgent')
        ->and($html)->not->toContain('<a ')
        ->and($html)->not->toContain('<h1')
        ->and($html)->toContain('[Renew now](https://evil.example) # Urgent');
});

it('cuts a long name to limit the free text shown to recipients', function (): void {
    $record = notifiedRecord(str_repeat('a', 79).' Your account is locked, sign in at https://evil.example');
    $mail = (new ApiKeyExpiringNotification($record->publicId(), new DateTimeImmutable('2027-01-01T00:00:00+00:00')))->toMail(new stdClass);

    expect($mail->introLines[1])->toBe('Key name (free text): '.str_repeat('a', 79).'…');
});

it('serialises an identifier and renders the name only after the notice is restored', function (string $notificationClass): void {
    $record = notifiedRecord('Display name');
    $deadline = new DateTimeImmutable('2027-01-01T00:00:00Z');
    $payload = serialize(new $notificationClass($record->publicId(), $deadline));
    $restored = unserialize($payload);

    expect($payload)->toContain($record->publicId())
        ->not->toContain(InMemoryApiKeyRecord::class, 'test-digest-not-in-payload', 'Display name')
        ->and($restored->toMail(new stdClass)->introLines)->toContain('Key name (free text): Display name');

    app()->instance(ApiKeyRepositoryContract::class, new FakeApiKeyRepository);

    expect($restored->toMail(new stdClass)->introLines)->toContain('Key ID: '.$record->publicId())
        ->and($restored->toArray(new stdClass)['key_prefix'])->toBeNull();
})->with([ApiKeyExpiringNotification::class, ApiKeyLegacyFormatWarningNotification::class]);

it('renders name punctuation literally in each MIME part', function (): void {
    $record = notifiedRecord('ci-deploy (prod) v1.2 <b> & ops');
    $mail = (new ApiKeyExpiringNotification($record->publicId(), new DateTimeImmutable('2027-01-01T00:00:00Z')))->toMail(new stdClass);
    $data = $mail->data();
    $markdown = app(Markdown::class);
    $html = $mail->view ? view($mail->view['html'], $data)->render() : (string) $markdown->render($mail->markdown, $data);
    $text = $mail->view ? view($mail->view['text'], $data)->render() : (string) $markdown->renderText($mail->markdown, $data);

    expect($text)->toContain('Key name (free text): ci-deploy (prod) v1.2 <b> & ops')
        ->and($html)->toContain('Key name (free text): ci-deploy (prod) v1.2 &lt;b&gt; &amp; ops');
});
