<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Idempotency;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Tests\Integration\Support\LegacyIdTestSupport;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/**
 * ConnectionIdempotencyStore 对 sand_system_idempotency_key 基线表的验证。
 * 需要 SAND_TEST_DB_URL。
 */
#[Group('integration')]
final class ConnectionIdempotencyStoreTest extends PgFileCase
{
    private static ?Connection $connection = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!self::$available) {
            return;
        }
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \LogicException('测试数据库连接串缺失');
        }
        self::$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    public static function tearDownAfterClass(): void
    {
        self::$connection?->close();
        self::$connection = null;
    }

    private function store(): ConnectionIdempotencyStore
    {
        $connection = self::$connection;
        if (!$connection instanceof Connection) {
            throw new \LogicException('测试数据库未连接');
        }

        return new ConnectionIdempotencyStore($connection);
    }

    private function hash(string $seed): string
    {
        return hash('sha256', $seed);
    }

    public function testRecordKeepsDefaultRetention(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'c-default', $this->hash('retention'), ['v' => 1]);

        self::assertEqualsWithDelta(
            (float) (IdempotencyStore::DEFAULT_RETENTION_HOURS * 3600),
            (float) self::readIdempotencyLifetimeSeconds(self::$userId, 'c-default'),
            2.0,
        );
    }

    public function testLegacyExpiredRowStaysActiveUntilCreateRetention(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'legacy-c', $this->hash('old'), ['v' => 'old']);
        self::moveIdempotencyTime(self::$userId, 'legacy-c', 25, 1);
        $found = $store->findActive(self::$userId, 'legacy-c');
        self::assertSame($this->hash('old'), $found['request_hash'] ?? null);

        // 49 小时前到期让两个时间仍相差 24 小时，继续模拟升级前旧行
        self::moveIdempotencyTime(self::$userId, 'legacy-c', 73, 49);
        self::assertNull($store->findActive(self::$userId, 'legacy-c'));
        $store->record(self::$userId, 'legacy-c', $this->hash('new'), ['v' => 'new']);
        $again = $store->findActive(self::$userId, 'legacy-c');
        self::assertSame($this->hash('new'), $again['request_hash'] ?? null);
    }

    public function testRejectsRetentionBelowMinimum(): void
    {
        $connection = self::$connection;
        if (!$connection instanceof Connection) {
            throw new \LogicException('测试数据库未连接');
        }
        $this->expectException(\InvalidArgumentException::class);
        new ConnectionIdempotencyStore($connection, IdempotencyStore::MIN_RETENTION_HOURS - 1);
    }
    public function testLegacyNumberingCompatibility(): void
    {
        $backup = LegacyIdTestSupport::enableLeased();
        try {
            $key = 'legacy-connection-' . bin2hex(random_bytes(4));
            $this->store()->record(self::$userId, $key, $this->hash('legacy-numbering'), ['v' => 1]);
            $keyColumn = SqlDialect::fromPdo(self::pdo())->identifier('key');
            $statement = self::pdo()->prepare(
                'SELECT id FROM sand_system_idempotency_key WHERE user_id = :user_id AND ' . $keyColumn . ' = :key'
            );
            $statement->execute(['user_id' => self::$userId, 'key' => $key]);
            LegacyIdTestSupport::assertSnowflakeId($statement->fetchColumn());
            $found = $this->store()->findActive(self::$userId, $key);
            self::assertSame($this->hash('legacy-numbering'), $found['request_hash'] ?? null);
        } finally {
            LegacyIdTestSupport::restoreEnv($backup);
        }
    }

}
