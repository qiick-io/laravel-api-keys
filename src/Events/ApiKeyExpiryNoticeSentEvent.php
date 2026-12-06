<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Events;

/**
 * @api Fired after an expiry notice is sent. `expiry_notified_at` is stamped
 * too, unless another run took the claim or the key's expiry changed in the
 * meantime: the command then warns that the notice was sent but not marked,
 * and a later run may send it again. Do not treat the event as proof that
 * the row is marked.
 *
 * Never carries secret material.
 */
final readonly class ApiKeyExpiryNoticeSentEvent
{
    public function __construct(
        public string $apiKeyId,
        public \DateTimeImmutable $expiresAt,
        public \DateTimeImmutable $notifiedAt,
        public ?string $organisationId = null,
    ) {}
}
