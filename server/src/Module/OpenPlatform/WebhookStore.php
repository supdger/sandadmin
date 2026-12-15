<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

interface WebhookStore
{
    public function saveSubscription(WebhookSubscription $subscription): void;

    public function resetSubscriptionFailures(string $subscriptionId): void;

    public function incrementSubscriptionFailure(string $subscriptionId, int $disableThreshold): void;

    public function findSubscription(string $id): ?WebhookSubscription;

    /** @return list<WebhookSubscription> */
    public function subscriptionsFor(string $orgKey, string $topic): array;

    public function addDelivery(WebhookDelivery $delivery): WebhookDelivery;

    public function saveDelivery(WebhookDelivery $delivery): void;

    /** 投递前原子复核认领持有权；临近过期时续租，失效返回 null。 */
    public function renewClaimedDelivery(
        WebhookDelivery $delivery,
        \DateTimeImmutable $leaseEnd,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        int $renewBeforeSeconds,
    ): ?\DateTimeImmutable;

    /** 只在认领计数与租约到期时间未被其他 worker 推进时保存结果。 */
    public function saveClaimedDelivery(WebhookDelivery $delivery, \DateTimeImmutable $leaseEnd): bool;

    public function findDelivery(string $subscriptionId, string $eventId): ?WebhookDelivery;

    /** @return list<WebhookDelivery> */
    public function claimDueDeliveries(\DateTimeImmutable $now, int $limit, int $leaseSeconds): array;
}
