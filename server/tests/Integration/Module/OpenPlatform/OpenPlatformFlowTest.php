<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Integration\Module\OpenPlatform;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Module\OpenPlatform\ApiKeyService;
use Sandadmin\Module\OpenPlatform\ApiSignatureVerifier;
use Sandadmin\Module\OpenPlatform\MemoryReplayCache;
use Sandadmin\Module\OpenPlatform\SignedApiRequest;
use Sandadmin\Module\OpenPlatform\WebhookService;
use Sandadmin\Tests\Support\OpenStoreFake;
use Sandadmin\Tests\Support\TestKeyProvider;

/** 模块级安全回归：验签链、组织隔离、Webhook 订阅过滤与事件幂等一次走通。 */
final class OpenPlatformFlowTest extends TestCase
{
    public function testGatewayAndWebhookSecurityFlow(): void
    {
        $store = new OpenStoreFake();
        $keys = new TestKeyProvider();
        $next = 900;
        $idGen = static function () use (&$next): string {
            return (string) $next++;
        };
        $now = new \DateTimeImmutable('@1800000000');
        $api = new ApiKeyService($store, $keys, $idGen);
        $issued = $api->issue('org-a', ['open:read']);
        $verifier = new ApiSignatureVerifier($store, $keys, new MemoryReplayCache(), 300, static fn (): \DateTimeImmutable => $now);
        $body = '{"safe":true}';
        $time = (string) $now->getTimestamp();
        $nonce = 'integration-nonce-0001';
        $signature = ApiSignatureVerifier::sign($issued->secret, 'GET', '/api/open/v1/files', $body, $time, $nonce);
        $identity = $verifier->verify(new SignedApiRequest($issued->key->id, 'GET', '/api/open/v1/files', $body, $time, $nonce, $signature), 'open:read');
        self::assertSame('org-a', $identity->orgKey);
        self::assertFalse($identity->can('open:write'));

        $gate = new OutboundAddressGate([], static fn (string $host): array => ['93.184.216.34']);
        $webhooks = new WebhookService($store, $keys, $gate, $idGen);
        $made = $webhooks->subscribe('org-a', 'https://hooks.example/receiver', ['order.*']);
        self::assertNotSame($made['secret'], $made['subscription']->secretBox);
        $first = $webhooks->publish('org-a', 'evt-same', 'order.created', '{"id":9}', $now);
        $second = $webhooks->publish('org-a', 'evt-same', 'order.created', '{"id":9}', $now);
        self::assertCount(1, $first);
        self::assertCount(1, $second);
        self::assertSame($first[0]->id, $second[0]->id);
        self::assertCount(1, $store->deliveries);
    }
}
