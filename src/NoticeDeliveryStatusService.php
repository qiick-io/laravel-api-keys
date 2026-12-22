<?php

declare(strict_types=1);

namespace Qiick\ApiKeys;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Jobs\DeliverApiKeyNoticeJob;

/** @internal Reports delivery from the deserialised copy run by Laravel's sync queue. */
final class NoticeDeliveryStatusService
{
    /** @var array<string, bool|null> Null means the job has not started. */
    private array $deliveries = [];

    /** @return 'sent'|'queued'|null */
    public function dispatch(Dispatcher $bus, DeliverApiKeyNoticeJob $job): ?string
    {
        $trackingId = (string) Str::uuid();
        $job->deliveryTrackingId = $trackingId;
        $this->deliveries[$trackingId] = null;

        try {
            $result = $bus->dispatch($job);

            return match ($this->deliveryState($trackingId)) {
                true => 'sent',
                false => null,
                null => $result === null ? 'queued' : null,
            };
        } finally {
            unset($this->deliveries[$trackingId]);
        }
    }

    /** A deferred job may outlive the command that dispatched it. */
    public function recordOutcome(string $trackingId, bool $isDelivered): void
    {
        if (array_key_exists($trackingId, $this->deliveries)) {
            $this->deliveries[$trackingId] = $isDelivered;
        }
    }

    private function deliveryState(string $trackingId): ?bool
    {
        return $this->deliveries[$trackingId];
    }
}
