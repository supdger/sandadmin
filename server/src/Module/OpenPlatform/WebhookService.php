<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Infra\Http\OutboundAddressGate;

/** Webhook 订阅与事件入队：订阅时先做 SSRF 校验，发送时统一出站客户端再强制复核。 */
final readonly class WebhookService
{
    /** @param \Closure(): string $idGen */
    public function __construct(
        private WebhookStore $store,
        private KeyProviderInterface $keys,
        private OutboundAddressGate $gate,
        private \Closure $idGen,
    ) {
    }

    /**
     * @param list<string> $topics
     *
     * @return array{subscription: WebhookSubscription, secret: string}
     */
    public function subscribe(string $orgKey, string $targetUrl, array $topics): array
    {
        if ($orgKey === '' || strlen($orgKey) > 64 || $topics === [] || strlen($targetUrl) > 1024) {
            throw new \InvalidArgumentException('组织、事件主题或目标地址不正确');
        }
        foreach ($topics as $topic) {
            if (strlen($topic) < 1 || strlen($topic) > 128 || preg_match('/\s/', $topic) === 1) {
                throw new \InvalidArgumentException('事件主题格式不正确');
            }
        }
        $this->gate->resolve($targetUrl);
        $secret = 'whs_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $subscription = new WebhookSubscription(($this->idGen)(), $orgKey, $targetUrl, array_values(array_unique($topics)), $this->keys->wrapKey($secret, $orgKey), 1, 0);
        $this->store->saveSubscription($subscription);
        return ['subscription' => $subscription, 'secret' => $secret];
    }

    /** @return list<WebhookDelivery> */
    public function publish(string $orgKey, string $eventId, string $topic, string $payload, \DateTimeImmutable $now): array
    {
        if ($eventId === '' || strlen($eventId) > 128 || $topic === '' || strlen($topic) > 128) {
            throw new \InvalidArgumentException('事件编号或主题不正确');
        }
        json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $deliveries = [];
        foreach ($this->store->subscriptionsFor($orgKey, $topic) as $subscription) {
            if ($subscription->status !== 1 || !$subscription->matches($topic)) {
                continue;
            }
            $existing = $this->store->findDelivery($subscription->id, $eventId);
            if ($existing !== null) {
                $deliveries[] = $existing;
                continue;
            }
            $delivery = new WebhookDelivery(($this->idGen)(), $subscription->id, $orgKey, $eventId, $topic, $payload, 'pending', 0, $now);
            $this->store->saveDelivery($delivery);
            $deliveries[] = $delivery;
        }
        return $deliveries;
    }
}
