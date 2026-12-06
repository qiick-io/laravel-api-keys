<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

/**
 * @api Request context for authentication.
 *
 * `ip` MUST be {@see Http\ClientIpService::from} / `Request::ip()` after TrustProxies
 * is configured correctly. Never pass raw X-Forwarded-For / X-Real-IP from
 * untrusted clients.
 *
 * `method`, `routeName`, `origin` and `referer` feed request restrictions.
 * Origin and Referer are client-supplied (defence in depth only).
 * Products supply the verified organisation and perimeter requirement from
 * their own routing and authorization policy. Only installation routes
 * outside Access may opt out of requiring a ceiling.
 */
final readonly class KeyContextData
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public ?string $ip,
        public ?string $userAgent = null,
        public ?string $method = null,
        public ?string $routeName = null,
        public ?string $origin = null,
        public ?string $referer = null,
        public array $attributes = [],
        public ?string $organisationId = null,
        public bool $isPerimeterRequired = true,
    ) {}
}
