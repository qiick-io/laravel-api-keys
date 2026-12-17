<?php

declare(strict_types=1);

/**
 * Package-only architecture rules. Naming, suffixes, strict types and readonly
 * DTOs are the shared qiick rules in NamingArchitectureTest.php (configured in
 * naming-architecture.php).
 *
 * Rules for Enums, Events and Testing grow as those namespaces appear.
 */
arch('the Laravel namespace only holds the service provider')
    ->expect('Qiick\ApiKeys\Laravel')
    ->toHaveSuffix('ServiceProvider');

arch('all package interfaces end with Contract')
    ->expect('Qiick\ApiKeys')
    ->interfaces()
    ->toHaveSuffix('Contract');

it('gives root services and data objects their fleet suffixes', function (): void {
    foreach (new DirectoryIterator(dirname(__DIR__, 2).'/src') as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $type = new ReflectionClass('Qiick\\ApiKeys\\'.$file->getBasename('.php'));
        $suffixPattern = $type->isReadOnly() ? '/Data$/' : '/(?:Service|Policy)$/';

        expect($type->getShortName())->toMatch($suffixPattern);
    }
});

/**
 * Public names freeze at 1.0, so a new class without a fleet role suffix must
 * be a recorded decision, not an accident. Keep this list identical to the
 * table in the decision file read below.
 */
const NAMING_EXCEPTIONS = [
    'Erasure\ApiKeysEraser',
    'Erasure\ErasureReport',
    'Export\ApiKeysExporter',
    'Testing\ArrayScopeVocabulary',
    'Testing\DummyMatchProbe',
];

it('gives every class a fleet role suffix or a recorded naming exception', function (): void {
    $sourceRoot = dirname(__DIR__, 2).'/src/';
    $roleSuffix = '/(?:Action|Builder|Command|Contract|Controller|Data|Enum|Event|Exception|Job|Listener|Middleware|Notification|Observer|Policy|Request|Resource|Response|Rule|Service|ServiceProvider|Trait)$/';
    $unlisted = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = str_replace('/', '\\', substr($file->getPathname(), strlen($sourceRoot), -strlen('.php')));
        $type = 'Qiick\\ApiKeys\\'.$name;

        // Function files are lower case and declare no type; autoloading one would redeclare its functions.
        if (! ctype_upper($file->getBasename()[0])) {
            continue;
        }

        expect(class_exists($type) || interface_exists($type) || trait_exists($type) || enum_exists($type))->toBeTrue();

        $isTestDouble = preg_match('/^Testing\\\\(?:Fake|InMemory|Fixed)/', $name) === 1;

        if (preg_match($roleSuffix, $name) !== 1 && ! $isTestDouble && ! in_array($name, NAMING_EXCEPTIONS, true)) {
            $unlisted[] = $name;
        }
    }

    expect($unlisted)->toBe([]);
});

it('keeps the naming exceptions identical to the recorded decision', function (): void {
    $decision = file_get_contents(dirname(__DIR__, 2).'/docs/decisions/2026-11-24-one-point-zero-checklist.md');
    $section = explode("\n## ", explode('## 2026-12-17 naming exceptions frozen at 1.0', (string) $decision)[1] ?? '')[0];
    preg_match_all('/^\| `([^`]+)` \|/m', $section, $rows);

    expect($rows[1])->toEqualCanonicalizing(NAMING_EXCEPTIONS)
        ->and(array_filter(NAMING_EXCEPTIONS, fn (string $name): bool => ! class_exists('Qiick\\ApiKeys\\'.$name)))->toBe([]);
});
