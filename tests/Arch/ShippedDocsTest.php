<?php

declare(strict_types=1);

it('ships every file that the shipped documentation links to', function (): void {
    $root = dirname(__DIR__, 2);
    preg_match_all('/^\/(\S+)\s+export-ignore$/m', (string) file_get_contents($root.'/.gitattributes'), $matches);
    $ignoredPaths = $matches[1];
    $isShipped = fn (string $path): bool => array_all($ignoredPaths, fn (string $ignored): bool => $path !== $ignored && ! str_starts_with($path, $ignored.'/'));

    $documents = [];

    foreach (['*.md', 'llms.txt', 'docs/*.md', 'docs/*/*.md'] as $pattern) {
        foreach (glob($root.'/'.$pattern) ?: [] as $file) {
            $documents[] = substr($file, strlen($root) + 1);
        }
    }

    $documents = array_filter($documents, $isShipped);
    $broken = [];

    foreach ($documents as $document) {
        preg_match_all('/\]\((?![a-z]+:|#)([^)#\s]+)/', (string) file_get_contents($root.'/'.$document), $links);

        foreach ($links[1] as $link) {
            $target = realpath(dirname($root.'/'.$document).'/'.$link);

            if ($target === false || ! $isShipped(substr($target, strlen((string) realpath($root)) + 1))) {
                $broken[] = "{$document} -> {$link}";
            }
        }
    }

    expect($documents)->toContain('README.md', 'UPGRADING.md', 'llms.txt', 'docs/security.md')
        ->and($broken)->toBe([]);
});
