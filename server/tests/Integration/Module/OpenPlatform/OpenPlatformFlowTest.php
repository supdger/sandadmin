<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\OpenPlatform;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\OpenPlatformStore;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Security\RedisReplayCache;
use Sandadmin\Module\OpenPlatform\ApiAuthException;
use Sandadmin\Module\OpenPlatform\ApiKeyService;
use Sandadmin\Module\OpenPlatform\ApiSignatureVerifier;
use Sandadmin\Module\OpenPlatform\SignedApiRequest;
use Sandadmin\Module\OpenPlatform\WebhookDeliveryEngine;
use Sandadmin\Module\OpenPlatform\WebhookService;
use Sandadmin\Tests\Integration\Support\OpenPlatformTestSchema;
use Sandadmin\Tests\Support\OpenPlatform\OpenPlatformHttpServer;
use Sandadmin\Tests\Support\TestKeyProvider;

/** 开放平台真实集成：双库仓储、共享 Redis nonce、本地 HTTP 收件与签名校验都不用内存替身。 */
final class OpenPlatformFlowTest extends TestCase
{
    private Connection $conn;

    private int $nextId = 910001;

    private string $redisPrefix = '';

    protected function setUp(): void
    {
        $this->conn = self::connect();
        OpenPlatformTestSchema::recreate($this->conn);
        $this->nextId = 910001;
        $this->redisPrefix = 'sand:test-open-replay:' . bin2hex(random_bytes(8)) . ':';
    }

    protected function tearDown(): void
    {
        if (isset($this->conn) && $this->conn->isConnected()) {
            OpenPlatformTestSchema::drop($this->conn);
            $this->conn->close();
        }
    }

    public function testGatewayWebhookAndRetryUseRealDatabaseHttpAndRedis(): void
    {
        $store = new OpenPlatformStore($this->conn);
        $keys = new TestKeyProvider();
        $idGen = function (): string {
            return (string) $this->nextId++;
        };
        $api = new ApiKeyService($store, $keys, $idGen);
        $issued = $api->issue('org-a', ['open:read']);
        $now = new \DateTimeImmutable('@1800000000');
        $verifier = new ApiSignatureVerifier($store, $keys, self::redisCache($this->redisPrefix), 300, static fn (): \DateTimeImmutable => $now);
        $identity = $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, 'nonce-integration-0001', (string) $now->getTimestamp()), 'open:read');
        self::assertSame('org-a', $identity->orgKey);
        self::assertFalse($identity->can('open:write'));

        $strictWebhooks = new WebhookService($store, $keys, new OutboundAddressGate(), $idGen);
        try {
            $strictWebhooks->subscribe('org-a', 'http://127.0.0.1:9/hook', ['order.*']);
            self::fail('未白名单的回环 Webhook 地址必须被 SSRF 闸门拒绝');
        } catch (OutboundException $error) {
            self::assertSame('ssrf', $error->kind());
        }

        $server = OpenPlatformHttpServer::start('pending');
        try {
            $gate = new OutboundAddressGate(['127.0.0.1']);
            $webhooks = new WebhookService($store, $keys, $gate, $idGen);
            $made = $webhooks->subscribe('org-a', $server->url . '/receiver', ['order.*']);
            self::assertNotSame($made['secret'], $made['subscription']->secretBox);
            $server->setSecret($made['secret']);
            $payload = '{"id":9}';
            $first = $webhooks->publish('org-a', 'evt-same', 'order.created', $payload, $now);
            $second = $webhooks->publish('org-a', 'evt-same', 'order.created', $payload, $now);
            self::assertCount(1, $first);
            self::assertCount(1, $second);
            self::assertSame($first[0]->id, $second[0]->id);
            self::assertSame(1, self::intValue($this->conn->fetchOne('SELECT COUNT(*) FROM sand_open_webhook_delivery')));

            $client = new CurlOutboundClient([
                'allow_private_hosts' => ['127.0.0.1'],
                'max_attempts' => 1,
                'connect_timeout_ms' => 1000,
                'total_timeout_ms' => 3000,
            ]);
            $engine = new WebhookDeliveryEngine($store, $keys, $client, 3, 1000, 300000, 5, static fn (int $max): int => 0, $gate);
            self::assertSame(1, $engine->deliverDue($now, 10));
            $pending = $store->findDelivery($made['subscription']->id, 'evt-same');
            self::assertNotNull($pending);
            self::assertSame('pending', $pending->state);
            self::assertSame(1, $pending->attemptCount);
            self::assertSame(500, $pending->responseStatus);
            self::assertGreaterThan($now, $pending->nextTime);
            self::assertSame(0, $engine->deliverDue($now, 10), '退避时间未到不得重复投递');

            self::assertSame(1, $engine->deliverDue($now->modify('+1 second'), 10));
            $done = $store->findDelivery($made['subscription']->id, 'evt-same');
            self::assertNotNull($done);
            self::assertSame('succeeded', $done->state);
            self::assertSame(2, $done->attemptCount);
            self::assertSame(200, $done->responseStatus);
            $requests = $server->requests();
            self::assertCount(2, $requests);
            foreach ($requests as $request) {
                self::assertTrue($request['valid'], '收件端必须用真实签名密钥验签通过');
                self::assertSame('evt-same', $request['event_id']);
                self::assertSame($done->id, $request['delivery_id']);
                self::assertSame($payload, $request['body']);
            }
        } finally {
            $server->stop();
        }
    }

    public function testKeyRotationRetireAndRevokeUseRealDatabaseRows(): void
    {
        $store = new OpenPlatformStore($this->conn);
        $keys = new TestKeyProvider();
        $service = new ApiKeyService($store, $keys, function (): string {
            return (string) $this->nextId++;
        });
        $issued = $service->issue('org-a', ['open:read']);
        $rotated = $service->rotate($issued->key);
        $now = new \DateTimeImmutable('@1800000000');
        $time = (string) $now->getTimestamp();
        $verifier = new ApiSignatureVerifier($store, $keys, self::redisCache($this->redisPrefix), 300, static fn (): \DateTimeImmutable => $now);

        $verifier->verify($this->signedRequest($issued->key->id, $issued->secret, 'nonce-rotation-old-001', $time), 'open:read');
        $verifier->verify($this->signedRequest($issued->key->id, $rotated->secret, 'nonce-rotation-new-001', $time), 'open:read');
        $stored = $store->findKey($issued->key->id);
        self::assertNotNull($stored);
        self::assertNotNull($stored->previousSecretBox);

        $retired = $service->retirePrevious($stored);
        try {
            $verifier->verify($this->signedRequest($retired->id, $issued->secret, 'nonce-rotation-old-002', $time), 'open:read');
            self::fail('旧密钥收口后不应继续可用');
        } catch (ApiAuthException $error) {
            self::assertSame('signature_invalid', $error->reason);
        }
        $verifier->verify($this->signedRequest($retired->id, $rotated->secret, 'nonce-rotation-new-002', $time), 'open:read');

        $revoked = $service->revoke($retired, $now);
        try {
            $verifier->verify($this->signedRequest($revoked->id, $rotated->secret, 'nonce-rotation-new-003', $time), 'open:read');
            self::fail('吊销后不应可用');
        } catch (ApiAuthException $error) {
            self::assertSame('key_revoked', $error->reason);
        }
    }

    public function testConcurrentNonceIsConsumedOnceAcrossDatabaseConnections(): void
    {
        $keys = new TestKeyProvider();
        $store = new OpenPlatformStore($this->conn);
        $service = new ApiKeyService($store, $keys, function (): string {
            return (string) $this->nextId++;
        });
        $issued = $service->issue('org-a', ['open:read']);
        $now = new \DateTimeImmutable('@1800000000');
        $time = (string) $now->getTimestamp();
        $nonce = 'nonce-concurrent-0001';
        $keyId = $issued->key->id;
        $secret = $issued->secret;
        $prefix = $this->redisPrefix;
        $dir = sys_get_temp_dir() . '/sand-open-nonce-' . bin2hex(random_bytes(6));
        if (!mkdir($dir) && !is_dir($dir)) {
            throw new \RuntimeException('并发 nonce 临时目录创建失败');
        }
        $startFile = $dir . '/start';

        $this->conn->close();
        $pids = [];
        for ($index = 0; $index < 4; $index++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('并发 nonce 测试 fork 失败');
            }
            if ($pid === 0) {
                $result = 'error';
                try {
                    $childConn = self::connect();
                    $childStore = new OpenPlatformStore($childConn);
                    $verifier = new ApiSignatureVerifier($childStore, $keys, self::redisCache($prefix), 300, static fn (): \DateTimeImmutable => $now);
                    $request = self::signedRequestStatic($keyId, $secret, $nonce, $time);
                    while (!is_file($startFile)) {
                        usleep(1000);
                    }
                    $verifier->verify($request, 'open:read');
                    $result = 'ok';
                    $childConn->close();
                } catch (ApiAuthException $error) {
                    $result = $error->reason;
                } catch (\Throwable) {
                    $result = 'error';
                }
                file_put_contents($dir . '/' . $index . '.result', $result, LOCK_EX);
                exit(0);
            }
            $pids[] = $pid;
        }
        file_put_contents($startFile, '1', LOCK_EX);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $results = [];
        for ($index = 0; $index < 4; $index++) {
            $file = $dir . '/' . $index . '.result';
            $results[] = is_file($file) ? trim((string) file_get_contents($file)) : 'missing';
        }
        foreach (glob($dir . '/*.result') ?: [] as $file) {
            unlink($file);
        }
        if (is_file($startFile)) {
            unlink($startFile);
        }
        rmdir($dir);
        $this->conn = self::connect();

        self::assertSame(1, count(array_filter($results, static fn (string $item): bool => $item === 'ok')), implode(',', $results));
        self::assertSame(3, count(array_filter($results, static fn (string $item): bool => $item === 'replay_rejected')), implode(',', $results));
    }

    private function signedRequest(string $keyId, string $secret, string $nonce, string $time): SignedApiRequest
    {
        return self::signedRequestStatic($keyId, $secret, $nonce, $time);
    }

    private static function signedRequestStatic(string $keyId, string $secret, string $nonce, string $time): SignedApiRequest
    {
        $body = '{"ok":true}';
        return new SignedApiRequest(
            $keyId,
            'POST',
            '/api/open/v1/orders',
            $body,
            $time,
            $nonce,
            ApiSignatureVerifier::sign($secret, 'POST', '/api/open/v1/orders', $body, $time, $nonce),
        );
    }

    private static function redisCache(string $prefix): RedisReplayCache
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('integration 套件必须有 PHP redis 扩展');
        }
        $host = getenv('SAND_TEST_REDIS_HOST');
        $port = getenv('SAND_TEST_REDIS_PORT');
        $redis = new \Redis();
        $redis->connect(is_string($host) && $host !== '' ? $host : '127.0.0.1', is_string($port) && ctype_digit($port) ? (int) $port : 6379, 1.0);

        return new RedisReplayCache(
            static fn (string $command, array $args): mixed => $redis->rawCommand($command, ...$args),
            $prefix,
        );
    }

    private static function connect(): Connection
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            throw new \RuntimeException('integration 套件必须有 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }

        return DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
