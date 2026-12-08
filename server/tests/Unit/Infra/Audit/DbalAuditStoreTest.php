<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChainVerifier;
use Sandadmin\Infra\Audit\AuditStorageException;
use Sandadmin\Infra\Audit\DbalAuditStore;
use Sandadmin\Tests\Support\AuditFixture;

final class DbalAuditStoreTest extends TestCase
{
    private Connection $connection;

    private DbalAuditStore $store;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_audit_event ('
            . 'id INTEGER PRIMARY KEY,'
            . 'chain_key VARCHAR(64) NOT NULL,'
            . 'chain_seq INTEGER NOT NULL,'
            . 'event_kind VARCHAR(32) NOT NULL,'
            . 'action VARCHAR(96) NOT NULL,'
            . 'summary VARCHAR(255) NOT NULL,'
            . 'actor_type VARCHAR(16) NOT NULL,'
            . 'actor_id VARCHAR(64) NULL,'
            . 'actor_name VARCHAR(64) NOT NULL,'
            . 'org_id INTEGER NOT NULL,'
            . 'trace_id VARCHAR(128) NOT NULL,'
            . 'ip VARCHAR(45) NULL,'
            . 'resource_type VARCHAR(64) NOT NULL,'
            . 'resource_id VARCHAR(128) NOT NULL,'
            . 'resource_label VARCHAR(128) NOT NULL,'
            . 'succeeded BOOLEAN NOT NULL,'
            . 'error_code VARCHAR(64) NULL,'
            . 'changes TEXT NOT NULL,'
            . 'metadata TEXT NOT NULL,'
            . 'payload TEXT NOT NULL,'
            . 'event_time DATETIME NOT NULL,'
            . 'previous_hash CHAR(64) NOT NULL,'
            . 'entry_hash CHAR(64) NOT NULL,'
            . 'create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'
        );
        $this->connection->executeStatement('CREATE UNIQUE INDEX uk_sand_system_audit_event_chain_seq ON sand_system_audit_event (chain_key, chain_seq)');
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_audit_chain_head ('
            . 'chain_key VARCHAR(64) PRIMARY KEY,'
            . 'head_seq INTEGER NOT NULL,'
            . 'head_hash CHAR(64) NOT NULL,'
            . 'update_time DATETIME NULL)'
        );
        $this->store = new DbalAuditStore($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testAppendTwoBatchesKeepsContinuousChainAndPassesVerification(): void
    {
        $this->store->appendBatch([AuditFixture::event('100000000000000001')]);
        $this->store->appendBatch([
            AuditFixture::event('100000000000000002'),
            AuditFixture::event('100000000000000003'),
        ]);

        (new AuditChainVerifier())->verify($this->store, 'org:1');
        $head = $this->store->chainHead('org:1');
        self::assertSame(3, $head->sequence);
        self::assertSame(3, count($this->store->chainRecords('org:1')));
    }

    public function testMixedOrganizationBatchKeepsIndependentChains(): void
    {
        $this->store->appendBatch([
            AuditFixture::event('100000000000000001', [], 2),
            AuditFixture::event('100000000000000002', [], 1),
        ]);

        (new AuditChainVerifier())->verify($this->store, 'org:1');
        (new AuditChainVerifier())->verify($this->store, 'org:2');
        self::assertSame(1, $this->store->chainHead('org:1')->sequence);
        self::assertSame(1, $this->store->chainHead('org:2')->sequence);
    }

    public function testInsertedRowsCarryRequiredEvidenceFields(): void
    {
        $this->store->appendBatch([AuditFixture::event('100000000000000001')]);

        $row = $this->connection->fetchAssociative(
            'SELECT actor_type, actor_id, actor_name, org_id, trace_id, ip, resource_type, resource_id, changes, payload FROM sand_system_audit_event'
        );
        self::assertIsArray($row);
        self::assertSame('user', $row['actor_type']);
        self::assertIsString($row['actor_id']);
        self::assertSame('7', $row['actor_id']);
        self::assertSame('操作人甲', $row['actor_name']);
        self::assertIsInt($row['org_id']);
        self::assertSame(1, $row['org_id']);
        self::assertSame('trace-fixture-1', $row['trace_id']);
        self::assertSame('127.0.0.1', $row['ip']);
        self::assertSame('setting', $row['resource_type']);
        self::assertSame('security', $row['resource_id']);
        self::assertIsString($row['changes']);
        self::assertStringContainsString('before', $row['changes']);
        self::assertIsString($row['payload']);
    }

    public function testBatchIsAtomicWhenAnyEventInsertFails(): void
    {
        $event = AuditFixture::event('100000000000000001');

        try {
            $this->store->appendBatch([$event, $event]);
            self::fail('重复事件号应让批次失败');
        } catch (AuditStorageException) {
            $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_event');
            self::assertIsInt($count);
            self::assertSame(0, $count);
            self::assertSame(0, $this->store->chainHead('org:1')->sequence);
        }
    }

    public function testAppendInsideOuterTransactionRollsBackWithBusinessTransaction(): void
    {
        $this->connection->beginTransaction();
        $this->store->appendBatch([AuditFixture::event('100000000000000001')]);

        $this->connection->rollBack();

        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_event');
        self::assertIsInt($count);
        self::assertSame(0, $count);
        self::assertSame(0, $this->store->chainHead('org:1')->sequence);
    }

    public function testFailedBatchInsideOuterTransactionRollsBackOnlyAuditSavepoint(): void
    {
        $event = AuditFixture::event('100000000000000001');
        $this->connection->beginTransaction();
        $this->connection->insert('sand_system_audit_chain_head', [
            'chain_key' => 'org:999',
            'head_seq' => 0,
            'head_hash' => str_repeat('0', 64),
        ]);

        try {
            $this->store->appendBatch([$event, $event]);
            self::fail('重复事件号应让批次失败');
        } catch (AuditStorageException) {
            self::assertTrue($this->connection->isTransactionActive());
        }
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_event');
        self::assertIsInt($count);
        self::assertSame(0, $count);
        $outerRows = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_chain_head WHERE chain_key = ?', ['org:999']);
        self::assertIsInt($outerRows);
        self::assertSame(1, $outerRows);
        $this->connection->rollBack();
    }
}
