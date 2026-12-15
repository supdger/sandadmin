<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Task\Clock;
use Sandadmin\Task\SystemClock;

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
        private int $leaseSeconds = 60,
        private ?Clock $clock = null,
    ) {
        $this->jitter = $jitter ?? static fn (int $max): int => $max > 0 ? random_int(0, $max) : 0;
    }

    public function deliverDue(\DateTimeImmutable $now, int $limit = 100): int
    {
        $done = 0;
        foreach ($this->store->claimDueDeliveries($now, $limit, $this->leaseSeconds) as $delivery) {
            $leaseEnd = $this->store->renewClaimedDelivery(
                $delivery,
                $delivery->nextTime,
                $this->clockNow(),
                $this->leaseSeconds,
                max(1, intdiv(max(1, $this->leaseSeconds), 3)),
            );
            if (!$leaseEnd instanceof \DateTimeImmutable) {
                break;
            }
            $subscription = $this->store->findSubscription($delivery->subscriptionId);
            if ($subscription === null || $subscription->status !== 1) {
                $delivery->state = 'cancelled';
                $delivery->error = ErrorText::detail('webhook_subscription_inactive_or_missing');
                if (!$this->store->saveClaimedDelivery($delivery, $leaseEnd)) {
                    break;
                }
                continue;
            }
            if (!$this->deliverOne($delivery, $subscription, $now, $leaseEnd)) {
                break;
            }
            $done++;
        }
        return $done;
    }

    private function deliverOne(WebhookDelivery $delivery, WebhookSubscription $subscription, \DateTimeImmutable $now, \DateTimeImmutable $leaseEnd): bool
    {
        // 每次投递前重新过严格 SSRF 闸门；即使订阅后 DNS 被改坏，也不会打到内网。
        try {
            ($this->gate ?? new OutboundAddressGate())->resolve($subscription->targetUrl);
        } catch (OutboundException $error) {
            $permanent = $this->failOrRetry($delivery, $now, $error->getMessage());
            if (!$this->store->saveClaimedDelivery($delivery, $leaseEnd)) {
                return false;
            }
            if ($permanent) {
                $this->store->incrementSubscriptionFailure($subscription->id, $this->circuitFailures);
            }

            return true;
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
                $permanent = $this->failOrRetry($delivery, $now, 'HTTP ' . $response->status);
            }
        } catch (OutboundException|\RuntimeException $error) {
            $permanent = $this->failOrRetry($delivery, $now, $error->getMessage());
        }
        if (!$this->store->saveClaimedDelivery($delivery, $leaseEnd)) {
            return false;
        }
        if (($permanent ?? false) === true) {
            $this->store->incrementSubscriptionFailure($subscription->id, $this->circuitFailures);
        } elseif ($delivery->state === 'succeeded') {
            $this->store->resetSubscriptionFailures($subscription->id);
        }

        return true;
    }

    private function clockNow(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? (new SystemClock())->now();
    }

    private function failOrRetry(WebhookDelivery $delivery, \DateTimeImmutable $now, string $error): bool
    {
        $delivery->error = mb_substr($error, 0, 240);
        if ($delivery->attemptCount < $this->maxAttempts) {
            $delay = min($this->maxDelayMs, $this->baseDelayMs * (2 ** min(10, $delivery->attemptCount - 1)));
            $delay += ($this->jitter)($this->baseDelayMs);
            $delivery->nextTime = $now->modify('+' . max(1, (int) ceil($delay / 1000)) . ' seconds');
            return false;
        }
        $delivery->state = 'failed';

        return true;
    }
}
