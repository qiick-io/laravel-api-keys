<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Enums;

/**
 * @api Fleet RFC 6750 / rate-limit error codes for {@see Exceptions\ApiKeyRejectionException}.
 */
enum KeyRejectionCodeEnum: string
{
    case InvalidToken = 'invalid_token';
    case InsufficientScope = 'insufficient_scope';
    case IpNotAllowed = 'ip_not_allowed';
    case RequestNotAllowed = 'request_not_allowed';
    case RateLimitExceeded = 'too_many_requests';
    case ServiceUnavailable = 'service_unavailable';
}
