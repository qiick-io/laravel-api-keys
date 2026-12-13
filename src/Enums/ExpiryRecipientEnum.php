<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Enums;

/**
 * @api Configurable roles for expiry notices (`api-keys.expiry.recipients`).
 */
enum ExpiryRecipientEnum: string
{
    case Owner = 'owner';
    case Issuer = 'issuer';
    case Organisation = 'organisation';
}
