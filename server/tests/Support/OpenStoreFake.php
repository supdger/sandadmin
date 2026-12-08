<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\OpenPlatform\ApiKey;
use Sandadmin\Module\OpenPlatform\ApiKeyStore;
use Sandadmin\Module\OpenPlatform\WebhookDelivery;
use Sandadmin\Module\OpenPlatform\WebhookStore;
use Sandadmin\Module\OpenPlatform\WebhookSubscription;

/** 测试用内存仓储；只验证模块语义，不代表生产共享存储。 */
final class OpenStoreFake implements ApiKeyStore, WebhookStore
{
    /** @var array<string, ApiKey> */
    public array $keys = [];

    /** @var array<string, WebhookSubscription> */
    public array $subscriptions = [];

    /** @var array<string, WebhookDelivery> */
    public array $deliveries = [];

    public function saveKey(ApiKey $key): void
    {
        $this->keys[$key->id] = $key;
    }

    public function findKey(string $id): ?ApiKey
    {
        return $this->keys[$id] ?? null;
    }

    public function saveSubscription(WebhookSubscription $subscription): void
    {
        $this->subscriptions[$subscription->id] = $subscription;
    }

    public function findSubscription(string $id): ?WebhookSubscription
    {
        return $this->subscriptions[$id] ?? null;
    }

    /** @return list<WebhookSubscription> */
    public function subscriptionsFor(string $orgKey, string $topic): array
    {
        return array_values(array_filter(
            $this->subscriptions,
            static fn (WebhookSubscription $item): bool => $item->orgKey === $orgKey && $item->matches($topic),
        ));
    }

    public function addDelivery(WebhookDelivery $delivery): WebhookDelivery
    {
        $existing = $this->findDelivery($delivery->subscriptionId, $delivery->eventId);
        if ($existing !== null) {
            return $existing;
        }
        $this->deliveries[$delivery->id] = $delivery;
        return $delivery;
    }

    public function saveDelivery(WebhookDelivery $delivery): void
    {
        $this->deliveries[$delivery->id] = $delivery;
    }

    public function findDelivery(string $subscriptionId, string $eventId): ?WebhookDelivery
    {
        foreach ($this->deliveries as $delivery) {
            if ($delivery->subscriptionId === $subscriptionId && $delivery->eventId === $eventId) {
                return $delivery;
            }
        }
        return null;
    }

    /** @return list<WebhookDelivery> */
    public function dueDeliveries(\DateTimeImmutable $now, int $limit): array
    {
        $due = array_values(array_filter(
            $this->deliveries,
            static fn (WebhookDelivery $item): bool => $item->state === 'pending' && $item->nextTime <= $now,
        ));
        usort($due, static fn (WebhookDelivery $a, WebhookDelivery $b): int => $a->nextTime <=> $b->nextTime);
        return array_slice($due, 0, $limit);
    }
}
