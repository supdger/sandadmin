<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Idempotency;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\Idempotency\IdempotencyConflict;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;
use Sandadmin\Tests\Integration\Support\LegacyIdTestSupport;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/**
 * PdoIdempotencyStore 对 sand_system_idempotency_key 基线表的验证。
 * 需要 SAND_TEST_DB_URL。
 */
#[Group('integration')]
final class PdoIdempotencyStoreTest extends PgFileCase
{
    private function store(): PdoIdempotencyStore
    {
        return new PdoIdempotencyStore(self::pdo());
    }

    private function hash(string $seed): string
    {
        return hash('sha256', $seed);
    }

    public function testRecordAndFindActive(): void
    {
        $store = $this->store();
        self::assertNull($store->findActive(self::$userId, 'k1'));

        $store->record(self::$userId, 'k1', $this->hash('req-a'), ['id' => '1', 'name' => 'x']);
        $found = $store->findActive(self::$userId, 'k1');
        self::assertNotNull($found);
        self::assertSame($this->hash('req-a'), $found['request_hash']);
        // json 列解码为对象（pgsql jsonb / mysql json 都不保序）
        self::assertEquals((object) ['id' => '1', 'name' => 'x'], $found['response']);
    }

    public function testKeysAreScopedByUser(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'shared', $this->hash('a'), ['v' => 1]);
        self::assertNull($store->findActive(self::$otherUserId, 'shared'));
    }

    public function testDuplicateRecordConflicts(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'k2', $this->hash('a'), ['v' => 1]);
        $this->expectException(IdempotencyConflict::class);
        $store->record(self::$userId, 'k2', $this->hash('a'), ['v' => 1]);
    }

    public function testExpiredRecordIsReplaced(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'k3', $this->hash('old'), ['v' => 'old']);
        // ck 约束要求 expire_time > create_time，两个时间要一并回拨
        self::moveIdempotencyTime(self::$userId, 'k3', 73, 1);
        self::assertNull($store->findActive(self::$userId, 'k3'));
        // 过期行已被清理，同键可重新记录
        $store->record(self::$userId, 'k3', $this->hash('new'), ['v' => 'new']);
        $found = $store->findActive(self::$userId, 'k3');
        self::assertSame($this->hash('new'), $found['request_hash'] ?? null);
    }

    public function testRecordKeepsDefaultRetention(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'k-default', $this->hash('retention'), ['v' => 1]);

        self::assertEqualsWithDelta(
            (float) (IdempotencyStore::DEFAULT_RETENTION_HOURS * 3600),
            (float) self::readIdempotencyLifetimeSeconds(self::$userId, 'k-default'),
            2.0,
        );
    }

    public function testLegacyExpiredRowStaysActiveUntilCreateRetention(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'legacy', $this->hash('old'), ['v' => 'old']);
        // 升级前写入的行只有 24 小时 expire_time，但 create_time 未满 72 小时时仍要可读
        self::moveIdempotencyTime(self::$userId, 'legacy', 25, 1);
        $found = $store->findActive(self::$userId, 'legacy');
        self::assertSame($this->hash('old'), $found['request_hash'] ?? null);

        // 49 小时前到期让两个时间仍相差 24 小时，继续模拟升级前旧行
        self::moveIdempotencyTime(self::$userId, 'legacy', 73, 49);
        self::assertNull($store->findActive(self::$userId, 'legacy'));
        $store->record(self::$userId, 'legacy', $this->hash('new'), ['v' => 'new']);
        $again = $store->findActive(self::$userId, 'legacy');
        self::assertSame($this->hash('new'), $again['request_hash'] ?? null);
    }

    public function testRejectsRetentionBelowMinimum(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PdoIdempotencyStore(self::pdo(), IdempotencyStore::MIN_RETENTION_HOURS - 1);
    }

    public function testEmptyObjectResponseRoundtrip(): void
    {
        $store = $this->store();
        $store->record(self::$userId, 'k4', $this->hash('d'), new \stdClass());
        $found = $store->findActive(self::$userId, 'k4');
        self::assertNotNull($found);
        self::assertEquals(new \stdClass(), $found['response']);
    }
    public function testLegacyNumberingCompatibility(): void
    {
        $backup = LegacyIdTestSupport::enableLeased();
        try {
            $key = 'legacy-pdo-' . bin2hex(random_bytes(4));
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
