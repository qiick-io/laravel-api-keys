<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

use Qiick\ApiKeys\Enums\ExpiryRecipientEnum;

/**
 * @api Resolves who receives an expiry notice for a key.
 *
 * Roles come from config (`owner`, `issuer`, `organisation`); the product maps
 * them to notifiable entities.
 */
interface ExpiryRecipientResolverContract
{
    /**
     * @param  list<ExpiryRecipientEnum>  $roles
     * @return iterable<object>
     */
    public function recipientsFor(ApiKeyRecordContract $record, array $roles): iterable;
}
