<?php

declare(strict_types=1);

/**
 * This repo's settings for the shared `NamingArchitectureTest.php` (qiick standards).
 *
 * Written once by the sync, never overwritten or checked: it is this repo's own.
 * Package-only rules (Laravel namespace, Fake test doubles, @api surface) are in
 * `PackageArchitectureTest.php`.
 */
return [
    'namespace' => 'Qiick\ApiKeys',

    'ignoring' => [
        'Notifications' => [
            // Fleet notification names match config keys / externa command.
            'Qiick\ApiKeys\Notifications\ApiKeyExpiringNotification',
            'Qiick\ApiKeys\Notifications\ApiKeyLegacyFormatWarningNotification',
        ],
    ],

    'suffixes' => [
        'Laravel' => 'ServiceProvider',
    ],
];
