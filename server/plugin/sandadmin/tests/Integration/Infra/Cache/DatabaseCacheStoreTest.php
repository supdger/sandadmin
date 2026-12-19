<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Cache\CacheKey;
use Sandadmin\Infra\Cache\DatabaseCacheStore;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/**
 * DB 缓存副本真库验证：预热行读写、到期判定、同键保留 id、二进制大值
 * 与 201 条过期数据的分批硬删。需要 SAND_TEST_DB_URL 指向已铺
 * 0009-0011 迁移的临时库。
 */
final class DatabaseCacheStoreTest extends TestCase
{
    private static ?string $url = null;

    private ?Connection $conn = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        self::$url = $url;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->conn->executeStatement('DELETE FROM sand_system_cache');
        IntegrationSnowflakeFactory::ensureRuntime();
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    private function store(): DatabaseCacheStore
    {
        self::assertNotNull($this->conn);

        return new DatabaseCacheStore($this->conn);
    }

    private function key(string $biz, string $schema = 'v1', string $data = 'd1'): CacheKey
    {
        return CacheKey::create('deploy-test', 'dict', 'core', $schema, $data, $biz);
    }

    public function testPreparedRowsAndBatchedExpiry(): void
    {
        self::assertNotNull($this->conn);
        $store = $this->store();

        // 有效行：预热写入后可点查回读，载荷原样（含二进制安全的大值）
        $valid = $this->key('color:list');
        $bigPayload = json_encode(['pad' => str_repeat('x', 30000)], JSON_THROW_ON_ERROR);
        $store->storeRows([[
            'id' => SnowflakeRuntime::next(),
            'digest' => $valid->digest(),
            'payload' => $bigPayload,
            'ttl_seconds' => 1800,
        ]]);
        // 空值占位行
        $negative = $this->key('color:missing');
        $store->storeRows([[
            'id' => SnowflakeRuntime::next(),
            'digest' => $negative->digest(),
            'payload' => null,
            'ttl_seconds' => 1800,
        ]]);
        // 过期行：直接写库拨针，绕过 storeRows 的正 TTL（夹具专用）
        $expired = $this->key('color:expired');
        $this->conn->executeStatement(
            'INSERT INTO sand_system_cache (id, cache_key, payload, expire_time, create_time, update_time)'
            . ' VALUES (:id, :digest, NULL, :expire_time, :create_time, :update_time)',
            [
                'id' => SnowflakeRuntime::next(),
                'digest' => $expired->digest(),
                'expire_time' => '2020-01-01 00:00:01.000',
                'create_time' => '2020-01-01 00:00:00.000',
                'update_time' => '2020-01-01 00:00:00.000',
            ],
            ['digest' => ParameterType::BINARY],
        );

        $rows = $store->findRows([$valid->digest(), $negative->digest(), $expired->digest()]);
        self::assertArrayHasKey(bin2hex($valid->digest()), $rows);
        self::assertArrayHasKey(bin2hex($negative->digest()), $rows);
        // 过期行在点查里按数据库时间被过滤
        self::assertArrayNotHasKey(bin2hex($expired->digest()), $rows);
        $payload = $rows[bin2hex($valid->digest())]['payload'];
        if (is_resource($payload)) {
            $payload = stream_get_contents($payload);
        }
        self::assertSame($bigPayload, $payload);
        self::assertNull($rows[bin2hex($negative->digest())]['payload']);

        // 错版本摘要：数据版本进预映像，版本错位即物理 miss
        $wrongVersion = $this->key('color:list', 'v1', 'd2');
        $rows = $store->findRows([$wrongVersion->digest()]);
        self::assertSame([], $rows);

        // 同键刷新保留原 id，载荷与到期替换
        $firstIdRaw = $this->conn->fetchOne(
            'SELECT id FROM sand_system_cache WHERE cache_key = :digest',
            ['digest' => $valid->digest()],
            ['digest' => ParameterType::BINARY],
        );
        if (!is_int($firstIdRaw) && !(is_string($firstIdRaw) && ctype_digit($firstIdRaw))) {
            self::fail('缓存行 id 读数非法');
        }
        $firstId = (int) $firstIdRaw;
        $refreshed = json_encode(['pad' => 'refreshed'], JSON_THROW_ON_ERROR);
        $store->storeRows([[
            'id' => SnowflakeRuntime::next(),
            'digest' => $valid->digest(),
            'payload' => $refreshed,
            'ttl_seconds' => 1800,
        ]]);
        $row = $this->conn->fetchAssociative(
            'SELECT id, payload FROM sand_system_cache WHERE cache_key = :digest',
            ['digest' => $valid->digest()],
            ['digest' => ParameterType::BINARY],
        );
        self::assertIsArray($row);
        $rowId = $row['id'];
        if (!is_int($rowId) && !(is_string($rowId) && ctype_digit($rowId))) {
            self::fail('缓存行 id 形状非法');
        }
        self::assertSame($firstId, (int) $rowId);
        $payload = $row['payload'];
        if (is_resource($payload)) {
            $payload = stream_get_contents($payload);
        }
        self::assertSame($refreshed, $payload);

        // 201 条过期夹具：首批硬删 200、次批收尾 1、第三批零行结束
        for ($i = 0; $i < 201; $i++) {
            $this->conn->executeStatement(
                'INSERT INTO sand_system_cache (id, cache_key, payload, expire_time, create_time, update_time)'
                . ' VALUES (:id, :digest, NULL, :expire_time, :create_time, :update_time)',
                [
                    'id' => SnowflakeRuntime::next(),
                    'digest' => hash('sha256', 'expired-batch-' . $i, true),
                    'expire_time' => '2020-01-01 00:00:01.000',
                    'create_time' => '2020-01-01 00:00:00.000',
                    'update_time' => '2020-01-01 00:00:00.000',
                ],
                ['digest' => ParameterType::BINARY],
            );
        }
        // 第一批：过期 202 行（201 夹具 + 前面 1 行）取前 200
        $first = $store->deleteExpiredBatch(200);
        self::assertSame(200, $first);
        // 终止一批后续跑：第二批清剩余，零行即收尾
        $second = $store->deleteExpiredBatch(200);
        self::assertSame(2, $second);
        self::assertSame(0, $store->deleteExpiredBatch(200));
        // 有效行不受清理影响
        $remain = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_cache');
        if (!is_int($remain) && !(is_string($remain) && ctype_digit($remain))) {
            self::fail('COUNT 读数非法');
        }
        self::assertSame(2, (int) $remain);
    }

    public function testMeasureUsageCountsRowsAndBytes(): void
    {
        self::assertNotNull($this->conn);
        $store = $this->store();
        $payload = json_encode(['a' => str_repeat('x', 100)], JSON_THROW_ON_ERROR);
        $store->storeRows([[
            'id' => SnowflakeRuntime::next(),
            'digest' => $this->key('usage:one')->digest(),
            'payload' => $payload,
            'ttl_seconds' => 1800,
        ]]);
        $usage = $store->measureUsage();
        self::assertSame(1, $usage['rows']);
        self::assertSame(strlen($payload), $usage['bytes']);
    }
}
