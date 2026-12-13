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
