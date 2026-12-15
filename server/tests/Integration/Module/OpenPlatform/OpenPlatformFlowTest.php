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
use Sandadmin\Module\OpenPlatform\WebhookDelivery;
use Sandadmin\Module\OpenPlatform\WebhookDeliveryEngine;
use Sandadmin\Module\OpenPlatform\WebhookSubscription;
use Sandadmin\Module\OpenPlatform\WebhookService;
use Sandadmin\Tests\Integration\Support\OpenPlatformSchema;
use Sandadmin\Tests\Support\OpenPlatform\OpenPlatformServer;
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
        OpenPlatformSchema::recreate($this->conn);
        $this->nextId = 910001;
        $this->redisPrefix = 'sand:test-open-replay:' . bin2hex(random_bytes(8)) . ':';
    }

    protected function tearDown(): void
    {
        if (isset($this->conn) && $this->conn->isConnected()) {
            OpenPlatformSchema::drop($this->conn);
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

        $server = OpenPlatformServer::start('pending');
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


    public function testConcurrentRotateAndRevokeHaveExactlyOneWinner(): void
    {
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $store = new OpenPlatformStore($this->conn);
        $keys = new TestKeyProvider();
        $service = new ApiKeyService($store, $keys, function (): string {
            return (string) $this->nextId++;
        });
        $issued = $service->issue('org-a', ['open:read']);
        $snapshot = $issued->key;
        $now = new \DateTimeImmutable('@1800000000');
        $dir = sys_get_temp_dir() . '/sand-open-key-race-' . bin2hex(random_bytes(6));
        if (!mkdir($dir) && !is_dir($dir)) {
            throw new \RuntimeException('密钥竞态临时目录创建失败');
        }
        $startFile = $dir . '/start';
        $this->conn->close();
        $pids = [];
        foreach (['rotate', 'revoke'] as $mode) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('密钥竞态测试 fork 失败');
            }
            if ($pid === 0) {
                $result = 'error';
                try {
                    $childConn = self::connect();
                    $child = new ApiKeyService(new OpenPlatformStore($childConn), $keys, static fn (): string => 'race-child');
                    while (!is_file($startFile)) {
                        usleep(1000);
                    }
                    if ($mode === 'rotate') {
                        $child->rotate($snapshot);
                        $result = 'rotate-ok';
                    } else {
                        $child->revoke($snapshot, $now);
                        $result = 'revoke-ok';
                    }
                    $childConn->close();
                } catch (\RuntimeException) {
                    $result = 'conflict';
                } catch (\Throwable) {
                    $result = 'error';
                }
                file_put_contents($dir . '/' . $mode . '.result', $result, LOCK_EX);
                exit(0);
            }
            $pids[] = $pid;
        }
        file_put_contents($startFile, '1', LOCK_EX);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $results = [];
        foreach (['rotate', 'revoke'] as $mode) {
            $file = $dir . '/' . $mode . '.result';
            $results[$mode] = is_file($file) ? trim((string) file_get_contents($file)) : 'missing';
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_file($startFile)) {
            unlink($startFile);
        }
        rmdir($dir);
        $this->conn = self::connect();

        $winners = count(array_filter($results, static fn (string $item): bool => str_ends_with($item, '-ok')));
        self::assertSame(1, $winners, implode(',', $results));
        self::assertContains('conflict', $results);
        $final = (new OpenPlatformStore($this->conn))->findKey($snapshot->id);
        self::assertNotNull($final);
        if ($results['revoke'] === 'revoke-ok') {
            self::assertSame(2, $final->status);
            self::assertNotNull($final->revokeTime);
            self::assertNull($final->previousSecretHash, '吊销胜出时轮换不得复活或改写旧副本');
        } else {
            self::assertSame(1, $final->status);
            self::assertNotNull($final->previousSecretHash);
        }
    }


    public function testFailureThresholdExact(): void
    {
        $store = new OpenPlatformStore($this->conn);
        $store->saveSubscription(new WebhookSubscription('910110', 'org-a', 'https://example.com/hook', ['order.*'], 'box', 1, 0));

        for ($failure = 1; $failure <= 4; $failure++) {
            $store->incrementSubscriptionFailure('910110', 5);
            $current = $store->findSubscription('910110');
            self::assertNotNull($current);
            self::assertSame(1, $current->status, '第 ' . $failure . ' 次失败不得提前熔断');
            self::assertSame($failure, $current->failureCount);
        }

        $store->incrementSubscriptionFailure('910110', 5);
        $current = $store->findSubscription('910110');
        self::assertNotNull($current);
        self::assertSame(2, $current->status);
        self::assertSame(5, $current->failureCount);
    }

    public function testWebhookLeaseRenewalIsAtomicAndExpiredClaimIsRejected(): void
    {
        $store = new OpenPlatformStore($this->conn);
        $now = new \DateTimeImmutable('@1800000000');
        $store->saveSubscription(new WebhookSubscription('910120', 'org-a', 'https://example.com/hook', ['order.*'], 'box', 1, 0));
        $store->addDelivery(new WebhookDelivery('910121', '910120', 'org-a', 'evt-renew', 'order.created', '{}', 'pending', 0, $now));
        $claimed = $store->claimDueDeliveries($now, 10, 60);
        self::assertCount(1, $claimed);
        $delivery = $claimed[0];

        $renewalTime = $now->modify('+45 seconds');
        $renewed = $store->renewClaimedDelivery($delivery, $delivery->nextTime, $renewalTime, 60, 20);
        self::assertNotNull($renewed);
        self::assertSame($now->modify('+105 seconds')->getTimestamp(), $renewed->getTimestamp());
        self::assertSame($renewed->getTimestamp(), $delivery->nextTime->getTimestamp());
        $storedNext = $this->conn->fetchOne('SELECT next_time FROM sand_open_webhook_delivery WHERE id = 910121');
        self::assertTrue(is_scalar($storedNext));
        self::assertSame($renewed->getTimestamp(), (new \DateTimeImmutable((string) $storedNext))->getTimestamp());

        self::assertNull($store->renewClaimedDelivery($delivery, $delivery->nextTime, $now->modify('+106 seconds'), 60, 20));

        // 一秒租约在认领同一秒续期时新值与旧值相同；MySQL affected-rows=0 也不得误判丢锁。
        $store->addDelivery(new WebhookDelivery('910122', '910120', 'org-a', 'evt-same-lease', 'order.created', '{}', 'pending', 0, $now));
        $shortClaimed = $store->claimDueDeliveries($now, 10, 1);
        self::assertCount(1, $shortClaimed);
        $shortHeld = $store->renewClaimedDelivery($shortClaimed[0], $shortClaimed[0]->nextTime, $now, 1, 1);
        self::assertNotNull($shortHeld);
        self::assertSame($now->modify('+1 second')->getTimestamp(), $shortHeld->getTimestamp());
    }

    public function testConcurrentWebhookClaimsAreAtomicAcrossDatabaseConnections(): void
    {
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $store = new OpenPlatformStore($this->conn);
        $now = new \DateTimeImmutable('@1800000000');
        $store->saveSubscription(new WebhookSubscription('910100', 'org-a', 'https://example.com/hook', ['order.*'], 'box', 1, 0));
        $store->addDelivery(new WebhookDelivery('910101', '910100', 'org-a', 'evt-claim', 'order.created', '{}', 'pending', 0, $now));
        $dir = sys_get_temp_dir() . '/sand-open-claim-' . bin2hex(random_bytes(6));
        if (!mkdir($dir) && !is_dir($dir)) {
            throw new \RuntimeException('Webhook 认领竞态临时目录创建失败');
        }
        $startFile = $dir . '/start';
        $this->conn->close();
        $pids = [];
        for ($worker = 0; $worker < 4; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('Webhook 认领竞态测试 fork 失败');
            }
            if ($pid === 0) {
                $result = 'error';
                try {
                    $childConn = self::connect();
                    $childStore = new OpenPlatformStore($childConn);
                    while (!is_file($startFile)) {
                        usleep(1000);
                    }
                    $result = (string) count($childStore->claimDueDeliveries($now, 10, 60));
                    $childConn->close();
                } catch (\Throwable) {
                    $result = 'error';
                }
                file_put_contents($dir . '/' . $worker . '.result', $result, LOCK_EX);
                exit(0);
            }
            $pids[] = $pid;
        }
        file_put_contents($startFile, '1', LOCK_EX);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $counts = [];
        for ($worker = 0; $worker < 4; $worker++) {
            $file = $dir . '/' . $worker . '.result';
            $counts[] = is_file($file) ? trim((string) file_get_contents($file)) : 'missing';
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_file($startFile)) {
            unlink($startFile);
        }
        rmdir($dir);
        $this->conn = self::connect();

        self::assertSame(1, count(array_filter($counts, static fn (string $item): bool => $item === '1')), implode(',', $counts));
        self::assertSame(3, count(array_filter($counts, static fn (string $item): bool => $item === '0')), implode(',', $counts));
        $row = $this->conn->fetchAssociative('SELECT attempt_count, next_time FROM sand_open_webhook_delivery WHERE id = 910101');
        self::assertIsArray($row);
        self::assertSame(1, self::intValue($row['attempt_count'] ?? null));
        $nextTime = $row['next_time'] ?? null;
        self::assertTrue(is_scalar($nextTime));
        self::assertGreaterThan($now->getTimestamp(), (new \DateTimeImmutable((string) $nextTime))->getTimestamp());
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
