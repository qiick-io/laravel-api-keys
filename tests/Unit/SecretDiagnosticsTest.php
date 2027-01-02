<?php

declare(strict_types=1);

use Illuminate\Foundation\Console\CliDumper as LaravelCliDumper;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\AuthenticationResultData;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;
use Qiick\ApiKeys\GeneratedTokenData;
use Qiick\ApiKeys\Laravel\ApiKeysServiceProvider;
use Qiick\ApiKeys\ParsedTokenData;
use Qiick\ApiKeys\RotationData;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\ApiKeys\Testing\FakeApiKeyRepository;
use Qiick\ApiKeys\Testing\InMemoryApiKeyRecord;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Symfony\Component\VarDumper\VarDumper;

mutates(AuthenticationResultData::class);
mutates(ApiKeysServiceProvider::class);

function secretDiagnosticFixtures(): array
{
    $now = new DateTimeImmutable('2026-01-15T12:00:00+00:00');
    $hostRecord = Mockery::mock(stdClass::class, ApiKeyRecordContract::class);
    $hostRecord->keyHash = 'diagnostic-secret-host-digest';
    $hostRecord->allows('publicId')->andReturn('host-record-id');

    $record = new InMemoryApiKeyRecord(
        keyHash: 'diagnostic-secret-digest',
        previousKeyHash: 'diagnostic-secret-grace-digest',
        expiresAt: $now->modify('+1 day'),
    );
    $repository = new FakeApiKeyRepository([$hostRecord, $record], $now);
    $repository->recordUsage($hostRecord, null, null, $now);
    $repository->expiryNotifications[] = ['record' => $hostRecord, 'notifiedAt' => $now];
    expect($repository->claimExpiryNotice($record, $now, 60, 'diagnostic-secret-lease'))->toBeTrue();

    return [
        new GeneratedTokenData(plainText: 'diagnostic-secret-issued', keyPrefix: 'public-prefix', keyHash: 'diagnostic-secret-issued-digest'),
        new ParsedTokenData('tst', TokenEnvironmentEnum::Test, 'ABCDEFGH', 'diagnostic-secret-parsed', 'public-prefix'),
        new RotationData('diagnostic-secret-rotated', 'public-prefix', 'diagnostic-secret-rotated-digest', 'diagnostic-secret-old-digest', $now, $now),
        new AuthenticationResultData(record: $hostRecord, grantedScopes: new ScopeSetData([]), usedPreviousSecret: true, legacyMatcherClass: stdClass::class),
        $record,
        $repository,
    ];
}

it('redacts native dumps and keeps the declared public property contracts', function (): void {
    $holders = secretDiagnosticFixtures();
    [$generated, $parsed, $rotation, $result, $record, $repository] = $holders;
    $cloner = new VarCloner;
    $dumper = new CliDumper;
    $dumper->setColors(false);

    ob_start();
    var_dump($holders);
    $nativeDump = ob_get_clean();

    expect($nativeDump)->not->toContain('diagnostic-secret-')
        ->and(print_r($holders, true))->not->toContain('diagnostic-secret-')
        ->and(var_export([$record, new FakeApiKeyRepository([$result->record])], true))->not->toContain('diagnostic-secret-')
        ->and(str_contains($dumper->dump($cloner->cloneVar($holders), true), 'diagnostic-secret-'))->toBeFalse()
        ->and($generated->plainText)->toBe('diagnostic-secret-issued')
        ->and($generated->keyHash)->toBe('diagnostic-secret-issued-digest')
        ->and($parsed->secret)->toBe('diagnostic-secret-parsed')
        ->and($rotation->newPlainText)->toBe('diagnostic-secret-rotated')
        ->and($rotation->newKeyHash)->toBe('diagnostic-secret-rotated-digest')
        ->and($rotation->previousKeyHash)->toBe('diagnostic-secret-old-digest')
        ->and($result->record)->toBe($repository->recordedUsages[0]['record'])
        ->and($repository->expiryNotifications[0]['record'])->toBe($result->record)
        ->and($record->keyHash())->toBe('diagnostic-secret-digest')
        ->and($record->previousKeyHash())->toBe('diagnostic-secret-grace-digest');

    expect(isset($generated->plainText, $generated->keyHash, $parsed->secret, $rotation->newPlainText, $rotation->newKeyHash, $rotation->previousKeyHash, $result->record, $repository->claimTokensUsed))->toBeTrue();

    foreach ([
        [$generated, 'plainText', 'string'],
        [$generated, 'keyHash', 'string'],
        [$parsed, 'secret', 'string'],
        [$rotation, 'newPlainText', 'string'],
        [$rotation, 'newKeyHash', 'string'],
        [$rotation, 'previousKeyHash', '?string'],
        [$result, 'record', ApiKeyRecordContract::class],
    ] as [$holder, $name, $type]) {
        $property = new ReflectionProperty($holder, $name);
        expect($property->isPublic())->toBeTrue()
            ->and($property->isReadOnly())->toBeTrue()
            ->and((string) $property->getType())->toBe($type);
    }

    $withoutGrace = new RotationData('new', 'public-prefix', 'hash', null, null, new DateTimeImmutable('2026-01-15'));
    expect($withoutGrace->previousKeyHash)->toBeNull()
        ->and(isset($withoutGrace->previousKeyHash))->toBeFalse()
        ->and(fn () => $generated->plainText = 'replace')->toThrow(Error::class);

    $clone = clone $repository;
    $clone->claimTokensUsed[] = 'diagnostic-secret-another-lease';
    expect($repository->claimTokensUsed)->toBe(['diagnostic-secret-lease'])
        ->and($clone->claimTokensUsed)->toHaveCount(2)
        ->and($record->withKeyHash('new-digest')->keyHash())->toBe('new-digest')
        ->and($record->withPrevious(null, null)->previousKeyHash())->toBeNull();

    $history = [];
    $clone->claimTokensUsed = &$history;
    $clone->claimTokensUsed[] = 'diagnostic-secret-replaced-lease';
    expect($history)->toBe(['diagnostic-secret-replaced-lease']);
});

it('redacts every credential holder in Laravel dump output', function (): void {
    $holders = [
        ...secretDiagnosticFixtures(),
        new InMemoryApiKeyRecord(metadata: ['note' => 'diagnostic-secret-private-metadata']),
    ];
    $originalCasters = AbstractCloner::$defaultCasters;
    $originalHandler = VarDumper::setHandler(null);

    try {
        // Build Laravel's handler before registration, even if another test already installed the casters.
        foreach ($holders as $holder) {
            unset(AbstractCloner::$defaultCasters[$holder::class]);
        }

        LaravelCliDumper::register($this->app->basePath(), $this->app['config']->get('view.compiled'));
        $handler = VarDumper::setHandler(null);
        VarDumper::setHandler($handler);
        expect($handler)->toBeInstanceOf(Closure::class);
        ['cloner' => $laravelCloner, 'dumper' => $dumper] = (new ReflectionFunction($handler))->getClosureUsedVariables();
        $output = new BufferedOutput;
        (new ReflectionProperty($dumper, 'output'))->setValue($dumper, $output);

        (new ApiKeysServiceProvider($this->app))->register();

        $freshCloner = new VarCloner;

        foreach ($holders as $holder) {
            dump($holder);
            $cloned = $freshCloner->cloneVar($holder);
            $expectedProperties = array_keys($holder->__debugInfo());
            expect(array_keys($laravelCloner->cloneVar($holder)->getValue()))
                ->toEqualCanonicalizing($expectedProperties, $holder::class)
                ->and(array_keys($cloned->getValue()))->toEqualCanonicalizing($expectedProperties, $holder::class)
                ->and(str_contains($dumper->dump($cloned, true), 'diagnostic-secret-'))->toBeFalse($holder::class);
        }

        $rendered = $output->fetch();
        expect(str_contains($rendered, 'diagnostic-secret-'))->toBeFalse()
            ->and($rendered)->toContain('[REDACTED]', 'public-prefix');
    } finally {
        AbstractCloner::$defaultCasters = $originalCasters;
        VarDumper::setHandler($originalHandler);
    }
});

it('preserves an invokable application dump handler when registering casters', function (): void {
    $handler = new class
    {
        public ?string $received = null;

        public function __invoke(string $value): void
        {
            $this->received = $value;
        }
    };
    $originalCasters = AbstractCloner::$defaultCasters;
    $originalHandler = VarDumper::setHandler($handler);

    try {
        (new ApiKeysServiceProvider($this->app))->register();

        dump('application dump handler');
        expect($handler->received)->toBe('application dump handler');
    } finally {
        AbstractCloner::$defaultCasters = $originalCasters;
        VarDumper::setHandler($originalHandler);
    }
});

it('redacts secrets in PHP and JSON serialization', function (): void {
    $holders = secretDiagnosticFixtures();
    expect(json_encode($holders, JSON_THROW_ON_ERROR))->not->toContain('diagnostic-secret-');

    foreach (array_slice($holders, 0, 3) as $holder) {
        $serialized = serialize($holder);
        expect($serialized)->not->toContain('diagnostic-secret-')
            ->and(fn () => unserialize($serialized))->toThrow(LogicException::class, 'must not be unserialized');
    }

    foreach (array_slice($holders, 3) as $holder) {
        expect(fn () => serialize($holder))->toThrow(LogicException::class, 'must not be serialized');

        $emptyPayload = sprintf('O:%d:"%s":0:{}', strlen($holder::class), $holder::class);
        expect(fn () => unserialize($emptyPayload))->toThrow(LogicException::class, 'must not be unserialized');
    }

    $result = $holders[3];
    $projection = [
        'grantedScopes' => $result->grantedScopes,
        'usedPreviousSecret' => true,
        'legacyMatcherClass' => stdClass::class,
    ];
    expect($result->__debugInfo())->toBe($projection)
        ->and($result->jsonSerialize())->toBe($projection);
});

it('marks holder inputs and hides records and lease tokens in exception traces', function (): void {
    foreach ([
        GeneratedTokenData::class => ['plainText', 'keyHash'],
        ParsedTokenData::class => ['secret'],
        RotationData::class => ['newPlainText', 'newKeyHash', 'previousKeyHash'],
        AuthenticationResultData::class => ['record'],
        InMemoryApiKeyRecord::class => ['keyHash', 'previousKeyHash'],
        FakeApiKeyRepository::class => ['records'],
    ] as $holder => $sensitiveParameters) {
        $constructor = new ReflectionMethod($holder, '__construct');
        $marked = array_filter($constructor->getParameters(), fn (ReflectionParameter $parameter): bool => $parameter->getAttributes(SensitiveParameter::class) !== []);
        expect(array_values(array_map(fn (ReflectionParameter $parameter): string => $parameter->name, $marked)))->toBe($sensitiveParameters);
    }

    expect((new ReflectionParameter([GeneratedTokenData::class, '__unserialize'], 'data'))->getAttributes(SensitiveParameter::class))->toHaveCount(1);

    foreach ([ApiKeyAuthenticationService::class, RotationService::class] as $service) {
        foreach ((new ReflectionClass($service))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if ((string) $parameter->getType() === ApiKeyRecordContract::class) {
                    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1, $method->getName());
                }
            }
        }
    }

    $hostRecord = Mockery::mock(stdClass::class, ApiKeyRecordContract::class);
    $hostRecord->keyHash = 'diagnostic-secret-host-digest';
    $hostRecord->allows('publicId')->andReturnUsing(static fn () => throw new RuntimeException('Fixture failed.'));
    $repository = new FakeApiKeyRepository;
    $priorSetting = ini_set('zend.exception_ignore_args', '0');

    try {
        $repository->releaseExpiryNotice($hostRecord, 'diagnostic-secret-lease');
        $this->fail('Expected the host record to throw.');
    } catch (RuntimeException $exception) {
        $frame = array_find($exception->getTrace(), fn (array $frame): bool => $frame['function'] === 'releaseExpiryNotice');
        expect($frame['args'][0])->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($frame['args'][1])->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($exception->getTraceAsString())->not->toContain('diagnostic-secret-');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $priorSetting);
    }
});

it('keeps secrets out of log context and array casts of the in-memory record', function (): void {
    $holders = secretDiagnosticFixtures();
    $formatter = new LineFormatter('%message% %context%');
    $log = $formatter->format(new LogRecord(new DateTimeImmutable, 'test', Level::Info, 'diagnostic', [
        'holders' => $holders,
        'cast' => (array) $holders[4],
    ]));

    expect($log)->toContain('diagnostic')->not->toContain('diagnostic-secret-');
});
