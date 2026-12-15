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

    public function saveActiveKeyChange(ApiKey $expected, ApiKey $next): bool
    {
        $current = $this->keys[$expected->id] ?? null;
        if ($current === null || $current->status !== 1 || $current->revokeTime !== null) {
            return false;
        }
        if ($current->secretHash !== $expected->secretHash || $current->previousSecretHash !== $expected->previousSecretHash) {
            return false;
        }
        $this->keys[$next->id] = $next;

        return true;
    }

    public function findKey(string $id): ?ApiKey
    {
        return $this->keys[$id] ?? null;
    }

    public function saveSubscription(WebhookSubscription $subscription): void
    {
        $this->subscriptions[$subscription->id] = $subscription;
    }

    public function resetSubscriptionFailures(string $subscriptionId): void
    {
        $subscription = $this->subscriptions[$subscriptionId] ?? null;
        if ($subscription !== null) {
            $subscription->failureCount = 0;
        }
    }

    public function incrementSubscriptionFailure(string $subscriptionId, int $disableThreshold): void
    {
        $subscription = $this->subscriptions[$subscriptionId] ?? null;
        if ($subscription !== null) {
            $subscription->failureCount++;
            if ($subscription->failureCount >= $disableThreshold) {
                $subscription->status = 2;
            }
        }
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

    public function renewClaimedDelivery(
        WebhookDelivery $delivery,
        \DateTimeImmutable $leaseEnd,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        int $renewBeforeSeconds,
    ): ?\DateTimeImmutable {
        $current = $this->deliveries[$delivery->id] ?? null;
        if ($current === null || $current->state !== 'pending' || $current->attemptCount !== $delivery->attemptCount || $current->nextTime != $leaseEnd || $leaseEnd <= $now) {
            return null;
        }
        if ($leaseEnd->getTimestamp() - $now->getTimestamp() > max(1, $renewBeforeSeconds)) {
            return $leaseEnd;
        }
        $renewedLeaseEnd = $now->modify('+' . max(1, $leaseSeconds) . ' seconds');
        $current->nextTime = $renewedLeaseEnd;
        $delivery->nextTime = $renewedLeaseEnd;

        return $renewedLeaseEnd;
    }

    public function saveClaimedDelivery(WebhookDelivery $delivery, \DateTimeImmutable $leaseEnd): bool
    {
        $current = $this->deliveries[$delivery->id] ?? null;
        if ($current === null || $current->attemptCount !== $delivery->attemptCount || $current->nextTime != $leaseEnd) {
            return false;
        }
        $this->deliveries[$delivery->id] = $delivery;

        return true;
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
    public function claimDueDeliveries(\DateTimeImmutable $now, int $limit, int $leaseSeconds): array
    {
        $due = array_values(array_filter(
            $this->deliveries,
            static fn (WebhookDelivery $item): bool => $item->state === 'pending' && $item->nextTime <= $now,
        ));
        usort($due, static fn (WebhookDelivery $a, WebhookDelivery $b): int => $a->nextTime <=> $b->nextTime);
        $claimed = [];
        foreach (array_slice($due, 0, $limit) as $item) {
            $item->attemptCount++;
            $item->nextTime = $now->modify('+' . max(1, $leaseSeconds) . ' seconds');
            $claimed[] = $item;
        }

        return $claimed;
    }
}
