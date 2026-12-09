<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\OutboundAddressGate;

/** Webhook 投递引擎：签名、指数退避、连续失败熔断停用；调度睡眠由 next_time 承载，不占 web 进程。 */
final readonly class WebhookDeliveryEngine
{
    /** @var \Closure(int): int */
    private \Closure $jitter;

    /** @param null|\Closure(int): int $jitter 入参上限毫秒，返回 0..上限 */
    public function __construct(
        private WebhookStore $store,
        private KeyProviderInterface $keys,
        private OutboundHttpClientInterface $client,
        private int $maxAttempts = 6,
        private int $baseDelayMs = 1000,
        private int $maxDelayMs = 300000,
        private int $circuitFailures = 5,
        ?\Closure $jitter = null,
        private ?OutboundAddressGate $gate = null,
    ) {
        $this->jitter = $jitter ?? static fn (int $max): int => $max > 0 ? random_int(0, $max) : 0;
    }

    public function deliverDue(\DateTimeImmutable $now, int $limit = 100): int
    {
        $done = 0;
        foreach ($this->store->dueDeliveries($now, $limit) as $delivery) {
            $subscription = $this->store->findSubscription($delivery->subscriptionId);
            if ($subscription === null || $subscription->status !== 1) {
                $delivery->state = 'cancelled';
                $delivery->error = ErrorText::detail('webhook_subscription_inactive_or_missing');
                $this->store->saveDelivery($delivery);
                continue;
            }
            $this->deliverOne($delivery, $subscription, $now);
            $done++;
        }
        return $done;
    }

    private function deliverOne(WebhookDelivery $delivery, WebhookSubscription $subscription, \DateTimeImmutable $now): void
    {
        $delivery->attemptCount++;
        // 每次投递前重新过严格 SSRF 闸门；即使订阅后 DNS 被改坏，也不会打到内网。
        try {
            ($this->gate ?? new OutboundAddressGate())->resolve($subscription->targetUrl);
        } catch (OutboundException $error) {
            $this->failOrRetry($delivery, $subscription, $now, $error->getMessage());
            $this->store->saveSubscription($subscription);
            $this->store->saveDelivery($delivery);
            return;
        }
        $timestamp = (string) $now->getTimestamp();
        $secret = $this->keys->unwrapKey($subscription->secretBox, $subscription->orgKey);
        $signature = hash_hmac('sha256', $timestamp . '.' . $delivery->payload, $secret);
        try {
            $response = $this->client->request(new OutboundRequest('POST', $subscription->targetUrl, [
                'content-type' => 'application/json',
                'x-sand-event' => $delivery->topic,
                'x-sand-event-id' => $delivery->eventId,
                'x-sand-delivery-id' => $delivery->id,
                'x-sand-timestamp' => $timestamp,
                'x-sand-signature' => 'sha256=' . $signature,
            ], $delivery->payload, 1, false));
            $delivery->responseStatus = $response->status;
            if ($response->status >= 200 && $response->status < 300) {
                $delivery->state = 'succeeded';
                $delivery->error = null;
                $subscription->failureCount = 0;
            } else {
                $this->failOrRetry($delivery, $subscription, $now, 'HTTP ' . $response->status);
            }
        } catch (OutboundException|\RuntimeException $error) {
            $this->failOrRetry($delivery, $subscription, $now, $error->getMessage());
        }
        $this->store->saveSubscription($subscription);
        $this->store->saveDelivery($delivery);
    }

    private function failOrRetry(WebhookDelivery $delivery, WebhookSubscription $subscription, \DateTimeImmutable $now, string $error): void
    {
        $delivery->error = mb_substr($error, 0, 240);
        if ($delivery->attemptCount < $this->maxAttempts) {
            $delay = min($this->maxDelayMs, $this->baseDelayMs * (2 ** min(10, $delivery->attemptCount - 1)));
            $delay += ($this->jitter)($this->baseDelayMs);
            $delivery->nextTime = $now->modify('+' . max(1, (int) ceil($delay / 1000)) . ' seconds');
            return;
        }
        $delivery->state = 'failed';
        $subscription->failureCount++;
        if ($subscription->failureCount >= $this->circuitFailures) {
            $subscription->status = 2;
        }
    }
}
