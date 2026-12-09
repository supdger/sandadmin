<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Unit\Module\OpenPlatform;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Http\Middleware\OpenApiAuthMiddleware;
use Sandadmin\Infra\Security\RedisReplayCache;
use Sandadmin\Module\OpenPlatform\ApiKeyService;
use Sandadmin\Module\OpenPlatform\ApiSignatureVerifier;
use Sandadmin\Module\OpenPlatform\MemoryReplayCache;
use Sandadmin\Module\OpenPlatform\OpenApiContext;
use Sandadmin\Tests\Support\OpenStoreFake;
use Sandadmin\Tests\Support\TestKeyProvider;
use Webman\Http\Request;
use Webman\Http\Response;

final class OpenApiRuntimeTest extends TestCase
{
    public function testMemoryReplayCacheExpiresAndStaysBounded(): void
    {
        $cache = new MemoryReplayCache(2);
        $now = new \DateTimeImmutable('@1000');
        self::assertTrue($cache->reserve('a', 1, $now));
        self::assertFalse($cache->reserve('a', 1, $now));
        self::assertTrue($cache->reserve('a', 1, $now->modify('+2 seconds')));
        self::assertTrue($cache->reserve('b', 10, $now));
        self::assertTrue($cache->reserve('c', 10, $now));
        self::assertCount(2, $cache->snapshot());
    }

    public function testRedisReplayReserveIsAtomicAndHasTtl(): void
    {
        $calls = [];
        $cache = new RedisReplayCache(static function (string $command, array $args) use (&$calls): mixed {
            $calls[] = [$command, $args];
            return count($calls) === 1 ? true : null;
        });
        $now = new \DateTimeImmutable('@1000');
        self::assertTrue($cache->reserve('digest', 3, $now));
        self::assertFalse($cache->reserve('digest', 3, $now));
        self::assertSame('SET', $calls[0][0]);
        self::assertSame(['sand:open-replay:digest', '1', 'PX', '3000', 'NX'], $calls[0][1]);
        $literal = new RedisReplayCache(static fn (string $command, array $args): mixed => 'OK');
        self::assertTrue($literal->reserve('digest', 3, $now));
    }

    public function testMiddlewareInjectsAndClearsIdentity(): void
    {
        $store = new OpenStoreFake();
        $keys = new TestKeyProvider();
        $service = new ApiKeyService($store, $keys, static fn (): string => 'key-1');
        $issued = $service->issue('org-a', ['open:read']);
        $now = new \DateTimeImmutable('@1800000000');
        $verifier = new ApiSignatureVerifier($store, $keys, new MemoryReplayCache(), 300, static fn (): \DateTimeImmutable => $now);
        $contextStore = new ArrayContextStore();
        $context = new OpenApiContext($contextStore);
        $middleware = new OpenApiAuthMiddleware($verifier, 'open:read', $context);
        $body = '{}';
        $time = (string) $now->getTimestamp();
        $nonce = 'middleware-nonce-001';
        $signature = ApiSignatureVerifier::sign($issued->secret, 'POST', '/api/open/v1/orders?b=2&a=1', $body, $time, $nonce);
        $request = $this->request($issued->key->id, $time, $nonce, $signature, $body);
        $response = $middleware->process($request, static function (Request $request) use ($context): Response {
            unset($request);
            TestCase::assertSame('org-a', $context->get()?->orgKey);
            return new Response(200, [], 'ok');
        });
        self::assertSame(200, $response->getStatusCode());
        self::assertNull($context->get());
        $contextStore->assertEmpty();
    }

    public function testMiddlewareRejectsWithoutLeakingIdentity(): void
    {
        $store = new OpenStoreFake();
        $keys = new TestKeyProvider();
        $service = new ApiKeyService($store, $keys, static fn (): string => 'key-1');
        $issued = $service->issue('org-a', ['open:read']);
        $now = new \DateTimeImmutable('@1800000000');
        $verifier = new ApiSignatureVerifier($store, $keys, new MemoryReplayCache(), 300, static fn (): \DateTimeImmutable => $now);
        $contextStore = new ArrayContextStore();
        $middleware = new OpenApiAuthMiddleware($verifier, 'open:read', new OpenApiContext($contextStore));
        $request = $this->request($issued->key->id, (string) $now->getTimestamp(), 'middleware-nonce-002', str_repeat('0', 64), '{}');
        $response = $middleware->process($request, static fn (Request $request): Response => new Response(200));
        self::assertSame(401, $response->getStatusCode());
        self::assertNull((new OpenApiContext($contextStore))->get());
        $contextStore->assertEmpty();
    }

    private function request(string $keyId, string $time, string $nonce, string $signature, string $body): Request
    {
        return new Request(
            "POST /api/open/v1/orders?b=2&a=1 HTTP/1.1\r\n"
            . "host: example.test\r\n"
            . 'x-sand-key-id: ' . $keyId . "\r\n"
            . 'x-sand-timestamp: ' . $time . "\r\n"
            . 'x-sand-nonce: ' . $nonce . "\r\n"
            . 'x-sand-signature: ' . $signature . "\r\n"
            . 'content-length: ' . strlen($body) . "\r\n\r\n"
            . $body,
        );
    }
}

final class ArrayContextStore implements ContextStoreInterface
{
    /** @var array<string, mixed> */
    private array $items = [];

    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->items[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function remove(string $key): void
    {
        unset($this->items[$key]);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->items);
    }

    public function assertEmpty(): void
    {
        TestCase::assertSame([], $this->items);
    }
}
