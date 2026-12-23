<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Migration\MigrationDialect;

/**
 * 数据库租约真库验证：两会话竞争、过期易主、fencing 写保护与 fence 单调性。
 * 需要 SAND_TEST_DB_URL 指向已铺基线（含 0009-0011）的临时库；
 * 受保护写入的受害者直接用 sand_system_cache——它就是本租约保护的对象。
 */
final class DatabaseLeaseLockTest extends TestCase
{
    private static ?string $url = null;

    private ?Connection $connA = null;
    private ?Connection $connB = null;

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
        $this->connA = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->connB = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->connA->executeStatement('DELETE FROM sand_system_lock');
        $this->connA->executeStatement('DELETE FROM sand_system_cache');
    }

    protected function tearDown(): void
    {
        foreach (['connA', 'connB'] as $each) {
            if ($this->$each instanceof Connection) {
                $this->$each->close();
                $this->$each = null;
            }
        }
    }

    private function registry(): LockRegistry
    {
        return LockRegistry::fromArray([
            'host.cache.prewarm' => ['backend' => 'database'],
            'host.cache.cleanup' => ['backend' => 'database'],
        ]);
    }

    private function lock(Connection $conn, string $owner): DatabaseLeaseLock
    {
        return new DatabaseLeaseLock($conn, $this->registry(), $owner);
    }

    /** 受保护写入样板：批首批末各一次 fencing，全部成功才提交。 */
    private function guardedCacheWrite(DatabaseLeaseLock $lock, DatabaseLease $lease, Connection $conn, string $digest): void
    {
        $conn->beginTransaction();
        try {
            $lock->guard($lease, $conn);
            $conn->executeStatement(
                'INSERT INTO sand_system_cache (id, cache_key, payload, expire_time, create_time, update_time)'
                . ' VALUES (999001, :digest, NULL, '
                . ($this->isMysql() ? 'UTC_TIMESTAMP(3) + INTERVAL 60 SECOND' : 'clock_timestamp() + interval \'60 seconds\'')
                . ', ' . ($this->isMysql() ? 'UTC_TIMESTAMP(3)' : 'clock_timestamp()') . ', ' . ($this->isMysql() ? 'UTC_TIMESTAMP(3)' : 'clock_timestamp()') . ')',
                ['digest' => hex2bin($digest) ?: ''],
                ['digest' => ParameterType::BINARY],
            );
            $lock->guard($lease, $conn);
            $conn->commit();
        } catch (\Throwable $error) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            throw $error;
        }
    }

    private function isMysql(): bool
    {
        self::assertNotNull($this->connA);

        return MigrationDialect::fromConnection($this->connA) === MigrationDialect::Mysql;
    }

    /** 把 cleanup 锁行人为拨到已过期：expire/update 同时回拨，满足 lease CHECK。 */
    private function ageLockRow(string $lockKey): void
    {
        self::assertNotNull($this->connA);
        $this->connA->executeStatement(
            'UPDATE sand_system_lock SET update_time = :past, expire_time = :soon WHERE lock_key = :key',
            [
                'past' => '2020-01-01 00:00:00.000',
                'soon' => '2020-01-01 00:00:01.000',
                'key' => $lockKey,
            ],
        );
    }

    private function cacheRowCount(): int
    {
        self::assertNotNull($this->connA);

        $count = $this->connA->fetchOne('SELECT COUNT(*) FROM sand_system_cache');
        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            self::fail('COUNT 查询返回了非整数值');
        }

        return (int) $count;
    }

    public function testExpiredOwnerCannotWriteAfterNewFence(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        $ownerA = str_repeat('a', 32);
        $ownerB = str_repeat('b', 32);
        $lockA = $this->lock($this->connA, $ownerA);
        $lockB = $this->lock($this->connB, $ownerB);
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);

        // A 领取后，B 在未过期前拿不到（已知忙返回 null）
        $leaseA = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $leaseA);
        self::assertNull($lockB->acquire($resource));

        // A 的租约自然过期（拨时针模拟），B 领取成功且 fence 单调加一
        $this->ageLockRow('host.cache.cleanup');
        $leaseB = $lockB->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $leaseB);
        self::assertSame($leaseA->fenceToken() + 1, $leaseB->fenceToken());

        // 旧持有人 A 的 fencing 核验必须失败：fence 已易主，受保护写入一行都不许进
        $digest = hash('sha256', 'victim-key');
        try {
            $connA = $this->connA;
        self::assertNotNull($connA);
        $this->guardedCacheWrite($lockA, $leaseA, $connA, $digest);
            self::fail('过期持有人的受保护写入必须被拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('fence_mismatch', $unavailable->reason());
        }
        self::assertSame(0, $this->cacheRowCount());

        // 新持有人 B 的受保护写入正常提交
        $connB = $this->connB;
        self::assertNotNull($connB);
        $this->guardedCacheWrite($lockB, $leaseB, $connB, $digest);
        self::assertSame(1, $this->cacheRowCount());
        $lockB->release($leaseB);
    }

    public function testUnknownGrantNeverAuthorizesWrite(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        $ownerA = str_repeat('a', 32);
        $lockA = $this->lock($this->connA, $ownerA);
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);

        $leaseA = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $leaseA);

        // 伪造许可：token 对不上、fence 对不上，两种都不得通过核验
        $forgedToken = DatabaseLease::create($resource, $ownerA, random_bytes(32), $leaseA->fenceToken(), 15000, hrtime(true) / 1e9, $leaseA->sessionGeneration());
        $this->connA->beginTransaction();
        try {
            $lockA->guard($forgedToken, $this->connA);
            self::fail('伪造 token 不得通过 fencing');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('fence_mismatch', $unavailable->reason());
        } finally {
            if ($this->connA->isTransactionActive()) {
                $this->connA->rollBack();
            }
        }
        // 伪造 fence：结果不明的授予重来不得承认——fence 加一伪造未来代数
        $forgedFence = DatabaseLease::create($resource, $ownerA, $leaseA->token(), $leaseA->fenceToken() + 1, 15000, hrtime(true) / 1e9, $leaseA->sessionGeneration());
        $this->connA->beginTransaction();
        try {
            $lockA->guard($forgedFence, $this->connA);
            self::fail('伪造 fence 不得通过 fencing');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('fence_mismatch', $unavailable->reason());
        } finally {
            if ($this->connA->isTransactionActive()) {
                $this->connA->rollBack();
            }
        }
        self::assertSame(0, $this->cacheRowCount());

        // 结果不明场景的另一面：真实持有人仍在租约内，正当核验不受影响
        $this->connA->beginTransaction();
        $lockA->guard($leaseA, $this->connA);
        $this->connA->rollBack();
        $lockA->release($leaseA);
    }


    public function testLostGrantCommitResponseNeverAuthorizesWrite(): void
    {
        self::assertNotNull($this->connA);
        self::assertNotNull($this->connB);
        self::assertIsString(self::$url);
        $params = DatabaseUrlParser::parse(self::$url);
        $probe = DriverManager::getConnection($params);
        $commitLost = new CommitLosingConnection($params, $probe->getDriver());
        $ownerA = str_repeat('a', 32);
        $lockA = new DatabaseLeaseLock($commitLost, $this->registry(), $ownerA);
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);
        $commitLost->loseNextCommit();

        try {
            $lockA->acquire($resource);
            self::fail('锁授予提交回包丢失时必须按结果不明拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('commit_unknown', $unavailable->reason());
        }

        // 极端情形是服务端其实已提交、客户端没收到回包：调用方仍拿不到许可，
        // 不得写一行；另一会话也只能看到已占用，而不是可安全重放。
        self::assertSame(0, $this->cacheRowCount());
        $lockB = $this->lock($this->connB, str_repeat('b', 32));
        self::assertNull($lockB->acquire($resource), '提交实际成功但回包丢失时，后来者只能看到真实占用');
        $this->connA->executeStatement("DELETE FROM sand_system_lock WHERE lock_key = 'host.cache.cleanup'");
    }

    public function testGuardRequiresActiveTransaction(): void
    {
        self::assertNotNull($this->connA);
        $lockA = $this->lock($this->connA, str_repeat('a', 32));
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);
        $lease = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $lease);

        try {
            $lockA->guard($lease, $this->connA);
            self::fail('没有活跃事务时 fencing 必须拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('transaction_inactive', $unavailable->reason());
        }
        $lockA->release($lease);
    }

    public function testReconnectChangesSessionGenerationAndRejectsLease(): void
    {
        self::assertNotNull($this->connA);
        $lockA = $this->lock($this->connA, str_repeat('a', 32));
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);
        $lease = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $lease);

        $this->connA->close();
        $this->connA->beginTransaction();
        try {
            $lockA->guard($lease, $this->connA);
            self::fail('物理主库会话代次变化后旧租约必须拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('session_mismatch', $unavailable->reason());
        } finally {
            if ($this->connA->isTransactionActive()) {
                $this->connA->rollBack();
            }
        }
    }

    public function testFenceSurvivesRelease(): void
    {
        self::assertNotNull($this->connA);
        $ownerA = str_repeat('a', 32);
        $lockA = $this->lock($this->connA, $ownerA);
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);

        $first = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $first);
        self::assertSame(1, $first->fenceToken());
        $lockA->release($first);

        // 释放清空三件套但保留 fence
        $row = $this->connA->fetchAssociative(
            'SELECT owner_id, lease_token, expire_time, fence_token FROM sand_system_lock WHERE lock_key = :key',
            ['key' => 'host.cache.cleanup'],
        );
        self::assertIsArray($row);
        self::assertNull($row['owner_id']);
        self::assertNull($row['lease_token']);
        self::assertNull($row['expire_time']);
        $fence = $row['fence_token'];
        if (!is_int($fence) && !(is_string($fence) && ctype_digit($fence))) {
            self::fail('fence_token 读数非法');
        }
        self::assertSame(1, (int) $fence);

        // 再领取 fence 继续单调加一，不倒退
        $second = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $second);
        self::assertSame(2, $second->fenceToken());

        // 续租不换 fence；过期（人工拨针）后不可续
        $renewed = $lockA->renew($second);
        self::assertSame(2, $renewed->fenceToken());
        $lockA->release($renewed);
    }

    public function testMysqlLeaseGuardStaysValidAcrossStatusClockTick(): void
    {
        if (!$this->isMysql()) {
            self::assertFalse($this->isMysql(), 'MySQL 会话代次稳定回归只在 MySQL 集成库执行');

            return;
        }
        self::assertNotNull($this->connA);
        $lockA = $this->lock($this->connA, str_repeat('a', 32));
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);
        $lease = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $lease);

        $deadline = microtime(true) + 1.2;
        do {
            $this->connA->beginTransaction();
            try {
                $lockA->guard($lease, $this->connA);
            } finally {
                if ($this->connA->isTransactionActive()) {
                    $this->connA->rollBack();
                }
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        $lockA->release($lease);
    }

    public function testMysqlRestrictedApplicationUserCanAcquireLease(): void
    {
        if (!$this->isMysql()) {
            self::assertFalse($this->isMysql(), 'MySQL 受限账号回归只在 MySQL 集成库执行');

            return;
        }
        self::assertNotNull($this->connA);
        self::assertIsString(self::$url);
        $params = DatabaseUrlParser::parse(self::$url);
        $database = $params['dbname'] ?? null;
        if (!is_string($database) || $database === '') {
            self::fail('MySQL 测试 URL 缺少 dbname');
        }
        $user = 'sand_lease_restricted';
        $password = 'sand_lease_restricted_pw';
        $quotedUser = "'" . $user . "'@'%'";
        try {
            $this->connA->executeStatement('CREATE USER IF NOT EXISTS ' . $quotedUser . " IDENTIFIED BY '" . $password . "'");
            $this->connA->executeStatement(
                'GRANT SELECT, INSERT, UPDATE, DELETE ON `' . str_replace('`', '``', $database) . '`.sand_system_lock TO ' . $quotedUser,
            );
            $params['user'] = $user;
            $params['password'] = $password;
            $restricted = DriverManager::getConnection($params);
            try {
                $lock = $this->lock($restricted, str_repeat('r', 32));
                $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);
                $lease = $lock->acquire($resource);
                self::assertInstanceOf(DatabaseLease::class, $lease, '只有业务表权限的 MySQL 账号也必须能证明物理会话代次');
                $lock->release($lease);
            } finally {
                $restricted->close();
            }
        } finally {
            $this->connA->executeStatement('DROP USER IF EXISTS ' . $quotedUser);
        }
    }

    public function testRenewAfterExpiryRejected(): void
    {
        self::assertNotNull($this->connA);
        $ownerA = str_repeat('a', 32);
        $lockA = $this->lock($this->connA, $ownerA);
        $resource = LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE);

        $lease = $lockA->acquire($resource);
        self::assertInstanceOf(DatabaseLease::class, $lease);
        $this->ageLockRow('host.cache.cleanup');
        try {
            $lockA->renew($lease);
            self::fail('过期租约不得续期');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('expired', $unavailable->reason());
        }
    }

}


/** 测试专用连接：真实提交后模拟客户端没有收到提交回包。 */
final class CommitLosingConnection extends Connection
{
    private bool $loseCommit = false;

    public function loseNextCommit(): void
    {
        $this->loseCommit = true;
    }

    public function commit(): void
    {
        if (!$this->loseCommit) {
            parent::commit();

            return;
        }
        $this->loseCommit = false;
        parent::commit();
        throw new \RuntimeException('测试注入：锁授予提交回包丢失');
    }
}
