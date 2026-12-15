<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Unit\Module\OpenPlatform;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Domain\Http\OutboundResponse;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Module\OpenPlatform\WebhookDeliveryEngine;
use Sandadmin\Module\OpenPlatform\WebhookService;
use Sandadmin\Tests\Support\FixedClock;
use Sandadmin\Tests\Support\OpenStoreFake;
use Sandadmin\Tests\Support\TestKeyProvider;

final class WebhookServiceTest extends TestCase
{
    private OpenStoreFake $store;
    private TestKeyProvider $keys;
    private WebhookService $service;
    private \DateTimeImmutable $now;
    private int $nextId = 200;

    protected function setUp(): void
    {
        $this->store = new OpenStoreFake();
        $this->keys = new TestKeyProvider();
        $gate = new OutboundAddressGate([], static fn (string $host): array => $host === 'good.example' ? ['93.184.216.34'] : ['10.0.0.8']);
        $this->service = new WebhookService($this->store, $this->keys, $gate, function (): string {
            return (string) $this->nextId++;
        });
        $this->now = new \DateTimeImmutable('@1800000000');
    }

    public function testSubscribeRejectsPrivateTarget(): void
    {
        $this->expectException(OutboundException::class);
        $this->service->subscribe('org-a', 'http://127.0.0.1/hook', ['order.*']);
    }

    public function testSubscribeRejectsDnsPrivateTarget(): void
    {
        $this->expectException(OutboundException::class);
        $this->service->subscribe('org-a', 'https://bad.example/hook', ['order.*']);
    }

    public function testPublishFiltersTopicAndOrganization(): void
    {
        $one = $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        $this->service->subscribe('org-a', 'https://good.example/b', ['invoice.created']);
        $this->service->subscribe('org-b', 'https://good.example/c', ['order.*']);
        $deliveries = $this->service->publish('org-a', 'evt-1', 'order.created', '{"id":1}', $this->now);
        self::assertCount(1, $deliveries);
        self::assertSame($one['subscription']->id, $deliveries[0]->subscriptionId);
    }

    public function testDeliverySignsPayloadAndSucceeds(): void
    {
        $made = $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        $this->service->publish('org-a', 'evt-1', 'order.created', '{"id":1}', $this->now);
        $client = new FakeOutboundClient([new OutboundResponse(200, [], '{}')]);
        $engine = new WebhookDeliveryEngine($this->store, $this->keys, $client, 3, 1000, 60000, 2, static fn (int $max): int => 0, new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']));
        self::assertSame(1, $engine->deliverDue($this->now));
        $request = $client->requests[0] ?? null;
        self::assertInstanceOf(OutboundRequest::class, $request);
        $time = $request->headers['x-sand-timestamp'];
        $expected = 'sha256=' . hash_hmac('sha256', $time . '.' . '{"id":1}', $made['secret']);
        self::assertSame($expected, $request->headers['x-sand-signature']);
        self::assertSame('succeeded', array_values($this->store->deliveries)[0]->state);
        self::assertSame(0, $made['subscription']->failureCount);
    }

    public function testFailureBacksOffThenFinalFailureCounts(): void
    {
        $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        $this->service->publish('org-a', 'evt-1', 'order.created', '{"id":1}', $this->now);
        $client = new FakeOutboundClient([new OutboundResponse(500, [], ''), new OutboundResponse(500, [], '')]);
        $engine = new WebhookDeliveryEngine($this->store, $this->keys, $client, 2, 1000, 60000, 2, static fn (int $max): int => 0, new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']));
        $engine->deliverDue($this->now);
        $delivery = array_values($this->store->deliveries)[0];
        self::assertSame('pending', $delivery->state);
        self::assertSame(1800000001, $delivery->nextTime->getTimestamp());
        $engine->deliverDue($this->now->modify('+1 second'));
        self::assertSame('failed', $delivery->state);
        self::assertSame(1, array_values($this->store->subscriptions)[0]->failureCount);
    }


    public function testEngineBlocksPrivateTargetEvenWhenSubscriptionPreexists(): void
    {
        $subscription = new \Sandadmin\Module\OpenPlatform\WebhookSubscription('sub-private', 'org-a', 'http://127.0.0.1/hook', ['order.*'], $this->keys->wrapKey('secret', 'org-a'), 1, 0);
        $this->store->saveSubscription($subscription);
        $delivery = new \Sandadmin\Module\OpenPlatform\WebhookDelivery('dl-private', 'sub-private', 'org-a', 'evt-private', 'order.created', '{}', 'pending', 0, $this->now);
        $this->store->saveDelivery($delivery);
        $client = new FakeOutboundClient([new OutboundResponse(200, [], '{}')]);
        $gate = new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']);
        $engine = new WebhookDeliveryEngine($this->store, $this->keys, $client, 1, 1000, 60000, 2, static fn (int $max): int => 0, $gate);
        $engine->deliverDue($this->now);
        self::assertSame([], $client->requests);
        self::assertSame('failed', $delivery->state);
    }

    public function testCircuitDisablesSubscriptionAfterConsecutiveFailures(): void
    {
        $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        foreach (['e1', 'e2'] as $eventId) {
            $this->service->publish('org-a', $eventId, 'order.created', '{"id":1}', $this->now);
        }
        $client = new FakeOutboundClient([new OutboundResponse(500, [], ''), new OutboundResponse(500, [], '')]);
        $engine = new WebhookDeliveryEngine($this->store, $this->keys, $client, 1, 1000, 60000, 2, static fn (int $max): int => 0, new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']));
        self::assertSame(2, $engine->deliverDue($this->now));
        $subscription = array_values($this->store->subscriptions)[0];
        self::assertSame(2, $subscription->failureCount);
        self::assertSame(2, $subscription->status);
    }

    public function testNearExpiryLeaseIsRenewedBeforeDelivery(): void
    {
        $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        $this->service->publish('org-a', 'evt-renew', 'order.created', '{"id":1}', $this->now);
        $clock = new FixedClock('2027-01-15 08:00:00');
        $clock->advance(45);
        $client = new FakeOutboundClient([new OutboundResponse(200, [], '{}')]);
        $engine = new WebhookDeliveryEngine(
            $this->store,
            $this->keys,
            $client,
            3,
            1000,
            60000,
            2,
            static fn (int $max): int => 0,
            new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']),
            clock: $clock,
        );

        self::assertSame(1, $engine->deliverDue($this->now));
        $delivery = array_values($this->store->deliveries)[0];
        self::assertSame('succeeded', $delivery->state);
        self::assertSame(1800000105, $delivery->nextTime->getTimestamp());
    }

    public function testExpiredLeaseStopsBatchBeforeAnyDelivery(): void
    {
        $this->service->subscribe('org-a', 'https://good.example/a', ['order.*']);
        foreach (['evt-expired-1', 'evt-expired-2'] as $eventId) {
            $this->service->publish('org-a', $eventId, 'order.created', '{"id":1}', $this->now);
        }
        $clock = new FixedClock('2027-01-15 08:00:00');
        $clock->advance(61);
        $client = new FakeOutboundClient([new OutboundResponse(200, [], '{}'), new OutboundResponse(200, [], '{}')]);
        $engine = new WebhookDeliveryEngine(
            $this->store,
            $this->keys,
            $client,
            3,
            1000,
            60000,
            2,
            static fn (int $max): int => 0,
            new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']),
            clock: $clock,
        );

        self::assertSame(0, $engine->deliverDue($this->now));
        self::assertSame([], $client->requests);
        foreach (array_values($this->store->deliveries) as $delivery) {
            self::assertSame('pending', $delivery->state);
        }
    }
}

final class FakeOutboundClient implements OutboundHttpClientInterface
{
    /** @var list<OutboundRequest> */
    public array $requests = [];

    /** @param list<OutboundResponse> $responses */
    public function __construct(private array $responses)
    {
    }

    public function request(OutboundRequest $request): OutboundResponse
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);
        if (!$response instanceof OutboundResponse) {
            throw new OutboundException('测试传输失败', 'transport');
        }
        return $response;
    }
}
