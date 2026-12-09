<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Id;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeDialect;
use Sandadmin\Infra\Id\IdNodeRepository;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Tests\Support\FileIdWitness;
use Sandadmin\Tests\Support\IdTestFactory;

/**
 * 节点登记真实双库行为：并发占用互斥、业务库回档拒发、过期旧 worker 晚到不能改写、
 * 恢复先取证再补永久行。0008 表结构由本测试在隔离库重建，不改动封存迁移。
 */
final class IdNodeRepositoryTest extends TestCase
{
    private Connection $conn;

    private IdNodeRepository $repository;

    private IdNodeTarget $target;

    private IdNodeDialect $dialect;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            throw new \RuntimeException('集成测试必须设置 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = self::database()->dbal();
        $this->dialect = IdNodeDialect::fromConnection($this->conn);
        $this->createNodeTable();
        $this->prove0008Applied();
        $this->repository = new IdNodeRepository($this->conn);
        $this->target = $this->repository->targetIdentity();
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->executeStatement("DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008'");
        }
    }

    public function testCompetingWorkersCannotAcquireSameNode(): void
    {
        [$firstCommand, $secondCommand] = $this->commands();
        $first = $firstCommand->acquire(100);
        try {
            $secondCommand->acquire(100);
            self::fail('另一 worker 不得抢占仍有效的节点租约');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::NodeBusy, $error->reason);
        }
        $row = $this->repository->readNode(100);
        self::assertNotNull($row);
        self::assertSame($first->ownerId, $row->ownerId);
        self::assertSame($first->endMs, $row->reservedUntilMs);
    }

    public function testRegistryRollbackCannotReuseLowerWatermark(): void
    {
        [$firstCommand, $secondCommand] = $this->commands();
        $firstCommand->acquire(100);
        $this->conn->executeStatement(
            'UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL, lease_expire_time = NULL, heartbeat_time = NULL, reserved_until_time = NULL WHERE node_id = 100',
        );
        try {
            $secondCommand->acquire(100);
            self::fail('登记库回档丢失见证水位时必须拒绝重新发号');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
    }

    public function testLateOldWorkerCannotRewriteAfterExpiredOwnerIsReplaced(): void
    {
        [$firstCommand, $secondCommand] = $this->commands();
        $first = $firstCommand->acquire(100);
        $now = $this->repository->sampleClock()->dbMs;
        $past = $this->dialect->formatMs($now - 20_000);
        $this->conn->executeStatement(
            'UPDATE sand_system_id_node SET lease_expire_time = :past, heartbeat_time = :past WHERE node_id = 100',
            ['past' => $past],
        );
        $second = $secondCommand->acquire(100);
        self::assertNotSame($first->ownerId, $second->ownerId);
        try {
            $firstCommand->renew($first);
            self::fail('旧 worker 的迟到的续租不得改写新持有者');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::RenewFailed, $error->reason);
        }
        $row = $this->repository->readNode(100);
        self::assertNotNull($row);
        self::assertSame($second->ownerId, $row->ownerId);
        self::assertSame($second->endMs, $row->reservedUntilMs);
    }

    public function testRecoveryRestoresMissingRowsOnlyAfterWitnessAuthorization(): void
    {
        [$command, , $witness] = $this->commands();
        $first = $command->acquire(100);
        $witness->freeze($this->freezeEvidence(), 1);
        $this->conn->executeStatement('DELETE FROM sand_system_id_node WHERE node_id IN (100, 101)');
        $command->recover($this->recoveryEvidence());
        self::assertSame('active', $witness->readDomain()->state);
        $restored = $this->repository->readNode(100);
        self::assertNotNull($restored);
        self::assertSame($first->endMs, $restored->reservedUntilMs);
        self::assertFalse($restored->occupied());
        $neverUsed = $this->repository->readNode(101);
        self::assertNotNull($neverUsed);
        self::assertNull($neverUsed->reservedUntilMs);
    }

    public function testRecoveryKeepsFrozenWhenDatabaseWatermarkExceedsEvidence(): void
    {
        [$command, , $witness] = $this->commands();
        $first = $command->acquire(100);
        $witness->freeze($this->freezeEvidence(), 1);
        $this->conn->executeStatement(
            'UPDATE sand_system_id_node SET reserved_until_time = :future WHERE node_id = 100',
            ['future' => $this->dialect->formatMs($first->endMs + 1)],
        );
        try {
            $command->recover($this->recoveryEvidence());
            self::fail('主库水位高于见证证据时禁止覆盖恢复');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
        self::assertSame('frozen', $witness->readDomain()->state);
    }

    /** @return array{0:IdNodeCommand,1:IdNodeCommand,2:FileIdWitness} */
    private function commands(): array
    {
        $witness = new FileIdWitness($this->target);
        $config = IdTestFactory::config(['allocation_mode' => 'lease', 'node_id' => '', 'node_range' => '100-102']);
        $firstStore = $this->repository;
        $secondStore = new IdNodeRepository(self::database()->dbal());
        $first = new IdNodeCommand($firstStore, $witness, $config, str_repeat('a', 32));
        $second = new IdNodeCommand($secondStore, $witness, $config, str_repeat('b', 32));
        $first->registerRange($this->registrationEvidence());

        return [$first, $second, $witness];
    }

    private function registrationEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'deployment=test-deployment',
            'range=100-102',
            'independent_witness=integration-witness-001',
            'old_primary_isolation=integration-isolation-001',
            'clean_range=integration-clean-range-001',
            'approval=integration-approval-001',
        ]);
    }

    private function freezeEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'independent_witness=integration-freeze-witness-001',
            'freeze=integration-freeze-001',
            'approval=integration-freeze-approval-001',
        ]);
    }

    private function recoveryEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'old_primary_isolation=integration-isolation-001',
            'recovery=integration-recovery-001',
            'approval=integration-recovery-approval-001',
        ]);
    }

    private function createNodeTable(): void
    {
        $this->conn->executeStatement('DROP TABLE IF EXISTS sand_system_id_node');
        if ($this->dialect === IdNodeDialect::Postgres) {
            $this->conn->executeStatement(<<<'SQL'
                CREATE TABLE sand_system_id_node (
                    id int GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    node_id smallint NOT NULL,
                    deployment_key varchar(64) NOT NULL,
                    allocation_mode varchar(8) NOT NULL,
                    owner_id varchar(32),
                    lease_token bytea,
                    lease_expire_time timestamptz(3),
                    heartbeat_time timestamptz(3),
                    reserved_until_time timestamptz(3),
                    create_time timestamptz(3) NOT NULL,
                    update_time timestamptz(3) NOT NULL,
                    delete_time timestamptz(3),
                    CONSTRAINT uk_sand_system_id_node_node_id UNIQUE (node_id)
                )
                SQL);
            return;
        }
        $this->conn->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_id_node (
                id int NOT NULL AUTO_INCREMENT PRIMARY KEY,
                node_id smallint NOT NULL,
                deployment_key varchar(64) NOT NULL,
                allocation_mode varchar(8) NOT NULL,
                owner_id varchar(32),
                lease_token varbinary(32),
                lease_expire_time datetime(3),
                heartbeat_time datetime(3),
                reserved_until_time datetime(3),
                create_time datetime(3) NOT NULL,
                update_time datetime(3) NOT NULL,
                delete_time datetime(3),
                CONSTRAINT uk_sand_system_id_node_node_id UNIQUE (node_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
            SQL);
    }

    private function prove0008Applied(): void
    {
        $this->conn->executeStatement("DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008'");
        $this->conn->executeStatement(
            'INSERT INTO sand_system_schema_migration (namespace, version, filename, checksum, direction, status, release_version, applied_by, execution_ms)'
            . " VALUES ('host', '0008', '0008_create_id_node.sql', :checksum, 'up', 'applied', 'test', 'integration', 0)",
            ['checksum' => str_repeat('0', 64)],
        );
    }

    private static function database(): ProcessDatabase
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);

        return new ProcessDatabase(['url' => $url, 'connect_timeout' => 2]);
    }
}
