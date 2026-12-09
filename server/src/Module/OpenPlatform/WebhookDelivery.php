<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

final class WebhookDelivery
{
    public function __construct(
        public readonly string $id,
        public readonly string $subscriptionId,
        public readonly string $orgKey,
        public readonly string $eventId,
        public readonly string $topic,
        public readonly string $payload,
        public string $state,
        public int $attemptCount,
        public \DateTimeImmutable $nextTime,
        public ?int $responseStatus = null,
        public ?string $error = null,
    ) {
    }
}
