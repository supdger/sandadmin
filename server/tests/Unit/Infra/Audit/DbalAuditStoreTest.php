<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChainCheckpoint;
use Sandadmin\Domain\Audit\AuditChainVerifier;
use Sandadmin\Domain\Audit\AuditChainViolationException;
use Sandadmin\Infra\Audit\AuditStorageException;
use Sandadmin\Infra\Audit\DbalCheckpointStore;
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
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_audit_checkpoint ('
            . 'chain_key VARCHAR(64) PRIMARY KEY,'
            . 'chain_seq INTEGER NOT NULL,'
            . 'chain_hash CHAR(64) NOT NULL,'
            . 'verify_time DATETIME NOT NULL)'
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

        (new AuditChainVerifier())->verify($this->store, 'org:1', new DbalCheckpointStore($this->connection));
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

        (new AuditChainVerifier())->verify($this->store, 'org:1', new DbalCheckpointStore($this->connection));
        (new AuditChainVerifier())->verify($this->store, 'org:2', new DbalCheckpointStore($this->connection));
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

    public function testAppendInsideOuterTransactionIsRejectedAsNotDurable(): void
    {
        $this->connection->beginTransaction();

        try {
            $this->store->appendBatch([AuditFixture::event('100000000000000001')]);
            self::fail('外层事务内的审计连接必须拒绝写入');
        } catch (AuditStorageException $exception) {
            self::assertStringContainsString('独立', $exception->getMessage());
        }

        $this->connection->rollBack();
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_event');
        self::assertIsInt($count);
        self::assertSame(0, $count);
        self::assertSame(0, $this->store->chainHead('org:1')->sequence);
    }

    public function testCheckpointStoreOnlyMovesForwardAndRejectsSameSequenceConflict(): void
    {
        $checkpoints = new DbalCheckpointStore($this->connection);
        $hashOne = str_repeat('1', 64);
        $hashTwo = str_repeat('2', 64);
        $checkpoints->saveCheckpoint(new AuditChainCheckpoint('org:1', 1, $hashOne));
        $checkpoints->saveCheckpoint(new AuditChainCheckpoint('org:1', 2, $hashTwo));
        $checkpoints->saveCheckpoint(new AuditChainCheckpoint('org:1', 1, $hashOne));

        $checkpoint = $checkpoints->checkpoint('org:1');
        self::assertNotNull($checkpoint);
        self::assertSame(2, $checkpoint->sequence);
        self::assertSame($hashTwo, $checkpoint->hash);

        $this->expectException(AuditStorageException::class);
        $checkpoints->saveCheckpoint(new AuditChainCheckpoint('org:1', 2, str_repeat('3', 64)));
    }

    public function testCursorReadsDisplayCopiesInPagesAndVerifierReplaysThem(): void
    {
        $this->store->appendBatch([
            AuditFixture::event('100000000000000001'),
            AuditFixture::event('100000000000000002'),
            AuditFixture::event('100000000000000003'),
        ]);

        $firstPage = $this->store->chainRecords('org:1', 0, 2, 1);
        self::assertCount(1, $firstPage);
        self::assertSame(1, $firstPage[0]->sequence);
        self::assertSame('更新了安全设置', $firstPage[0]->displayCopy['summary'] ?? null);
        $secondPage = $this->store->chainRecords('org:1', 1, 3, 2);
        self::assertSame([2, 3], array_map(static fn ($record): int => $record->sequence, $secondPage));

        (new AuditChainVerifier())->verify($this->store, 'org:1', new DbalCheckpointStore($this->connection), 1);
    }

    public function testVerifierRejectsEventsAboveRolledBackHead(): void
    {
        $this->store->appendBatch([
            AuditFixture::event('100000000000000001'),
            AuditFixture::event('100000000000000002'),
        ]);
        $firstHash = $this->connection->fetchOne('SELECT entry_hash FROM sand_system_audit_event WHERE chain_seq = 1');
        self::assertIsString($firstHash);
        $this->connection->update('sand_system_audit_chain_head', ['head_seq' => 1, 'head_hash' => $firstHash], ['chain_key' => 'org:1']);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('高于当前链头');
        (new AuditChainVerifier())->verify($this->store, 'org:1', new DbalCheckpointStore($this->connection));
    }
}
