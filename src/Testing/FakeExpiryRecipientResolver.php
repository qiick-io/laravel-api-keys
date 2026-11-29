<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Testing;

use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;

/**
 * @api Fixed recipient list for expiry-notice tests.
 */
final class FakeExpiryRecipientResolver implements ExpiryRecipientResolverContract
{
    use EnsuresTestingEnvironmentTrait;

    /**
     * @param  list<object>  $recipients
     */
    public function __construct(
        private array $recipients = [],
    ) {
        self::ensureTestingEnvironment();
    }

    public function recipientsFor(ApiKeyRecordContract $record, array $roles): iterable
    {
        return $this->recipients;
    }
}
