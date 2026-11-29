<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Qiick\ApiKeys\Contracts\EnvironmentResolverContract;
use Qiick\ApiKeys\Enums\TokenEnvironmentEnum;

/**
 * @internal Maps the Laravel app environment to live/test.
 *
 * `production` → live; everything else → test. An explicit `api-keys.environment`
 * config value overrides this when the service provider builds the codec.
 */
final class AppEnvironmentResolver implements EnvironmentResolverContract
{
    public function __construct(private bool $isProduction) {}

    public function environment(): TokenEnvironmentEnum
    {
        return $this->isProduction ? TokenEnvironmentEnum::Live : TokenEnvironmentEnum::Test;
    }
}
