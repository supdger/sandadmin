<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

interface WebhookStore
{
    public function saveSubscription(WebhookSubscription $subscription): void;

    public function findSubscription(string $id): ?WebhookSubscription;

    /** @return list<WebhookSubscription> */
    public function subscriptionsFor(string $orgKey, string $topic): array;

    public function addDelivery(WebhookDelivery $delivery): WebhookDelivery;

    public function saveDelivery(WebhookDelivery $delivery): void;

    public function findDelivery(string $subscriptionId, string $eventId): ?WebhookDelivery;

    /** @return list<WebhookDelivery> */
    public function dueDeliveries(\DateTimeImmutable $now, int $limit): array;
}
