<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditBufferFullException;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Domain\Audit\AuditChainVerifier;
use Sandadmin\Domain\Audit\AuditChainViolationException;
use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Domain\Audit\AuditEventFactory;
use Sandadmin\Domain\Audit\AuditEventKind;
use Sandadmin\Domain\Audit\AuditFlushException;
use Sandadmin\Domain\Audit\AuditRecorder;
use Sandadmin\Domain\Audit\AuditRedactionPipeline;
use Sandadmin\Infra\Audit\AuditFlushWorker;
use Sandadmin\Infra\Audit\AuditStorageException;
use Sandadmin\Infra\Audit\DbalCheckpointStore;
use Sandadmin\Infra\Audit\DbalAuditOutbox;
use Sandadmin\Infra\Audit\DbalAuditStore;
use Sandadmin\Infra\Audit\LazyAuditSink;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Tests\Integration\Support\AuditSchema;
use Sandadmin\Tests\Support\AuditFixture;
use Sandadmin\Tests\Support\FixedAuditClock;
use Sandadmin\Tests\Support\FixedAuditIds;

/**
 * 审计链真实双库验证：SAND_TEST_DB_URL 在 CI 分别指向 PostgreSQL 与 MySQL。
 * 表结构只认正式迁移；测试帮手只清场，不另建替身 schema。
 */
final class AuditRuntimeIntegrationTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = self::connect();
        AuditSchema::reset($this->conn);
    }

    protected function tearDown(): void
    {
        if (!isset($this->conn)) {
            return;
        }
        $this->conn->close();
    }

    public function testIndependentAuditCommitSurvivesBusinessRollback(): void
    {
        $businessProcess = new ProcessDatabase(['url' => getenv('SAND_TEST_DB_URL')]);
        $auditProcess = $businessProcess->independent();
        $auditConn = $auditProcess->dbal();
        $businessConn = $businessProcess->dbal();
        $store = new DbalAuditStore($auditConn);
        $recorder = self::recorder($store);
        $businessConn->beginTransaction();
        $businessConn->insert('sand_system_audit_chain_head', [
            'chain_key' => 'org:999',
            'head_seq' => 0,
            'head_hash' => str_repeat('0', 64),
        ]);

        $recorder->record(AuditFixture::draft(AuditEventKind::HighRiskOperation));
        $businessConn->rollBack();

        $rolledBackRows = $auditConn->fetchOne("SELECT COUNT(*) FROM sand_system_audit_chain_head WHERE chain_key = 'org:999'");
        if (!is_numeric($rolledBackRows)) {
            throw new \RuntimeException('业务回滚计数形状非法');
        }
        self::assertSame(0, (int) $rolledBackRows);
        self::assertSame(1, self::eventCount($auditConn));
        $auditConn->close();
        $businessConn->close();
    }

    public function testAuditConnectionReconnectsAfterServerDropsSession(): void
    {
        $auditProcess = (new ProcessDatabase(['url' => getenv('SAND_TEST_DB_URL')]))->independent();
        $connectionFactory = static function () use ($auditProcess): Connection {
            $auditProcess->beginUse();

            return $auditProcess->dbal();
        };
        $sink = new LazyAuditSink($connectionFactory);
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());
        $recorder = new AuditRecorder($factory, $buffer, $sink);
        $recorder->record(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        self::dropAuditSession($this->conn, $auditProcess->dbal());
        $recorder->record(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        self::assertSame(2, self::eventCount($auditProcess->dbal()));
        $auditProcess->dbal()->close();
    }

    public function testRedactedEventPersistsWithoutPlainSecrets(): void
    {
        $store = new DbalAuditStore($this->conn);
        $recorder = self::recorder($store);
        $privateKey = "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----";
        $recorder->record(AuditFixture::draft(AuditEventKind::ConfigurationChange, [
            'password' => ['before' => 'old-secret', 'after' => 'new-secret'],
            'private_key' => ['before' => $privateKey, 'after' => null],
            'recovery_codes' => ['before' => ['old-recovery-secret'], 'after' => ['new-recovery-secret']],
            'note' => ['before' => '{"password":"json-secret"}', 'after' => null],
        ]));

        $row = $this->conn->fetchAssociative('SELECT changes, metadata, payload, summary FROM sand_system_audit_event');
        self::assertIsArray($row);
        $joined = implode("\n", array_map(static fn (mixed $value): string => is_string($value) ? $value : '', $row));
        foreach (['old-secret', 'new-secret', 'json-secret', 'BEGIN PRIVATE KEY', 'old-recovery-secret', 'new-recovery-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $joined);
        }
        self::assertStringContainsString('[已脱敏]', $joined);
    }

    public function testPluralRecoveryCodesAreRedactedInOutboxPayload(): void
    {
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());
        $event = $factory->create(AuditFixture::draft(AuditEventKind::HighRiskOperation, [
            'recovery_codes' => ['before' => ['old-recovery-secret'], 'after' => ['new-recovery-secret']],
        ]));
        $outbox = new DbalAuditOutbox(
            fn (): Connection => $this->conn,
            new DbalAuditStore($this->conn),
            10,
            100,
            1024 * 1024,
        );

        $outbox->append($event);

        $payload = $this->conn->fetchOne('SELECT payload FROM sand_system_audit_outbox WHERE id = ?', [(int) $event->id]);
        self::assertIsString($payload);
        self::assertStringNotContainsString('old-recovery-secret', $payload);
        self::assertStringNotContainsString('new-recovery-secret', $payload);
        self::assertStringContainsString('[已脱敏]', $payload);
    }

    public function testNulPayloadIsRejectedBeforeOutboxEnqueue(): void
    {
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());

        try {
            $factory->create(AuditFixture::draft(AuditEventKind::HighRiskOperation, [
                'note' => ['before' => "bad\0text", 'after' => null],
            ]));
            self::fail('含 NUL 的审计负载必须在入队前拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('NUL', $error->getMessage());
        }
        $outboxRows = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_audit_outbox');
        self::assertSame(0, is_numeric($outboxRows) ? (int) $outboxRows : -1);
    }

    public function testEventTimeIsIndependentOfSessionTimezone(): void
    {
        $driver = $this->conn->getParams()['driver'] ?? '';
        if ($driver === 'pdo_pgsql') {
            $this->conn->executeStatement("SET TIME ZONE 'Asia/Shanghai'");
        } elseif ($driver === 'pdo_mysql') {
            $this->conn->executeStatement("SET time_zone = '+08:00'");
        } else {
            self::fail('审计集成测试只支持 PostgreSQL/MySQL');
        }
        $store = new DbalAuditStore($this->conn);
        self::recorder($store)->record(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        $records = $store->chainRecords('org:1');
        self::assertCount(1, $records);
        self::assertSame('2026-12-07T12:00:00.000000Z', $records[0]->displayCopy['event_time'] ?? null);
        $head = (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn));
        self::assertSame(1, $head->sequence);
    }

    public function testExpandedIpv6KeepsPayloadBytesAndPassesVerification(): void
    {
        $store = new DbalAuditStore($this->conn);
        self::recorder($store)->record(AuditFixture::draft(
            AuditEventKind::HighRiskOperation,
            null,
            [],
            '2001:db8:0:0:0:0:0:1',
        ));
        $payload = $this->conn->fetchOne('SELECT payload FROM sand_system_audit_event');
        self::assertIsString($payload);
        self::assertStringContainsString('2001:db8:0:0:0:0:0:1', $payload);

        $head = (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn));
        self::assertSame(1, $head->sequence);
    }

    public function testShutdownDrainPersistsBufferedEventsAndCheckpointVerificationPasses(): void
    {
        $store = new DbalAuditStore($this->conn);
        $buffer = new DbalAuditOutbox(fn (): Connection => $this->conn, $store, 10, 20, 1024 * 1024);
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());
        $recorder = new AuditRecorder($factory, $buffer, $store);
        $worker = new AuditFlushWorker($buffer, null, 60.0, 0.01, 1.0);
        $recorder->recordAsync(AuditFixture::draft(AuditEventKind::HighRiskOperation));
        $recorder->recordAsync(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        $worker->beginShutdown();

        self::assertTrue($worker->isDrained());
        self::assertSame(2, self::eventCount($this->conn));
        $checkpoints = new DbalCheckpointStore($this->conn);
        $head = (new AuditChainVerifier())->verify($store, 'org:1', $checkpoints, 1);
        self::assertSame(2, $head->sequence);
        self::assertSame(2, $checkpoints->checkpoint('org:1')?->sequence);
    }


    public function testPersistentOutboxRetriesFailedDeliveryThroughIndependentConnection(): void
    {
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());
        $event = $factory->create(AuditFixture::draft(AuditEventKind::HighRiskOperation));
        $outbox = new DbalAuditOutbox(
            fn (): Connection => $this->conn,
            new DbalAuditStore($this->conn),
            10,
            100,
            1024 * 1024,
        );
        $outbox->append($event);
        self::assertSame(1, $outbox->pendingCount());

        // 换一条独立数据库连接 replay，证明已受理事件不靠 worker 内存存活。
        $replayConn = self::connect();
        $outboxConn = self::connect();
        $replayOutbox = new DbalAuditOutbox(
            static fn (): Connection => $outboxConn,
            new DbalAuditStore($replayConn),
            10,
            100,
            1024 * 1024,
        );
        try {
            // 首轮不手写替身：真实数据库会话被服务端断开，投递必然失败；
            // 之后换一条健康连接重放，验证事件没有靠 worker 内存存活。
            self::dropAuditSession($this->conn, $replayConn);
            try {
                $replayOutbox->flush();
                self::fail('首次投递故障必须保留出箱事件');
            } catch (AuditFlushException) {
            }
            self::assertSame(1, $replayOutbox->pendingCount());
        } finally {
            $replayConn->close();
            $outboxConn->close();
        }

        $retryConn = self::connect();
        $retryStore = new DbalAuditStore($retryConn);
        $retryOutbox = new DbalAuditOutbox(
            static fn (): Connection => $retryConn,
            $retryStore,
            10,
            100,
            1024 * 1024,
        );
        try {
            $failure = $retryConn->fetchAssociative('SELECT attempts, last_error FROM sand_system_audit_outbox WHERE id = ?', [(int) $event->id]);
            self::assertIsArray($failure);
            if (!is_numeric($failure['attempts'])) {
                throw new \RuntimeException('出箱重试计数形状非法');
            }
            self::assertSame(1, (int) $failure['attempts']);
            self::assertIsString($failure['last_error']);

            self::assertSame(1, $retryOutbox->flush());
            self::assertSame(0, $retryOutbox->pendingCount());
            self::assertSame(1, self::eventCount($retryConn));
            $head = (new AuditChainVerifier())->verify($retryStore, 'org:1', new DbalCheckpointStore($retryConn));
            self::assertSame(1, $head->sequence);
        } finally {
            $retryConn->close();
        }
    }

    public function testOutboxRejectsFirstDeliveryWhenPayloadEventIdDiffers(): void
    {
        $rowId = '100000000000000101';
        $payload = AuditFixture::event($rowId)->canonicalPayload();
        $payload['id'] = '100000000000000102';
        $driver = $this->conn->getParams()['driver'] ?? '';
        $isMysql = $driver === 'pdo_mysql';
        if (!$isMysql && $driver !== 'pdo_pgsql') {
            self::fail('审计集成测试只支持 PostgreSQL/MySQL');
        }
        $dropSql = 'ALTER TABLE sand_system_audit_outbox DROP CONSTRAINT ck_sand_system_audit_outbox_payload_event_id';
        $addSql = 'ALTER TABLE sand_system_audit_outbox ADD CONSTRAINT ck_sand_system_audit_outbox_payload_event_id CHECK ('
            . ($isMysql
                ? "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.id')) IS NOT NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.id')) AS UNSIGNED) = id"
                : "(payload::jsonb ->> 'id') IS NOT NULL AND (payload::jsonb ->> 'id')::bigint = id")
            . ')';

        try {
            $this->conn->insert('sand_system_audit_outbox', [
                'id' => (int) $rowId,
                'payload' => AuditCanonicalJson::encode($payload),
                'attempts' => 0,
            ]);
            self::fail('数据库约束必须先拒绝行号与载荷事件号不一致的出箱行');
        } catch (\Doctrine\DBAL\Exception) {
        }

        $this->conn->executeStatement($dropSql);
        try {
            $this->conn->insert('sand_system_audit_outbox', [
                'id' => (int) $rowId,
                'payload' => AuditCanonicalJson::encode($payload),
                'attempts' => 0,
            ]);
            $outbox = new DbalAuditOutbox(
                fn (): Connection => $this->conn,
                new DbalAuditStore($this->conn),
                10,
                100,
                1024 * 1024,
            );

            try {
                $outbox->flush();
                self::fail('行号与载荷事件号不一致时首次投递必须拒绝确认');
            } catch (AuditStorageException $error) {
                self::assertStringContainsString('不一致', $error->getMessage());
            }

            self::assertSame(1, $outbox->pendingCount());
            self::assertNull($this->conn->fetchOne('SELECT deliver_time FROM sand_system_audit_outbox WHERE id = ?', [(int) $rowId]));
            self::assertSame(0, self::eventCount($this->conn));
        } finally {
            try {
                $this->conn->executeStatement('DELETE FROM sand_system_audit_outbox WHERE id = ?', [(int) $rowId]);
            } finally {
                $this->conn->executeStatement($addSql);
            }
        }
    }

    public function testOutboxByteCapAdmitsExactBoundaryAndRejectsCrossing(): void
    {
        $first = AuditFixture::event('100000000000000101');
        $second = AuditFixture::event('100000000000000102');
        $firstBytes = strlen(AuditCanonicalJson::encode($first->canonicalPayload()));
        $secondBytes = strlen(AuditCanonicalJson::encode($second->canonicalPayload()));
        self::assertSame($firstBytes, $secondBytes);

        $exactOutbox = new DbalAuditOutbox(
            fn (): Connection => $this->conn,
            new DbalAuditStore($this->conn),
            10,
            100,
            $firstBytes + $secondBytes,
        );
        $exactOutbox->append($first);
        $exactOutbox->append($second);
        self::assertSame(2, $exactOutbox->pendingCount());
        self::assertSame($firstBytes + $secondBytes, $exactOutbox->pendingBytes());

        AuditSchema::reset($this->conn);
        $crossingOutbox = new DbalAuditOutbox(
            fn (): Connection => $this->conn,
            new DbalAuditStore($this->conn),
            10,
            100,
            $firstBytes + $secondBytes - 1,
        );
        $crossingOutbox->append($first);
        try {
            $crossingOutbox->append($second);
            self::fail('越过字节上限的第二条事件必须被拒绝');
        } catch (AuditBufferFullException) {
        }
        self::assertSame(1, $crossingOutbox->pendingCount());
        self::assertSame($firstBytes, $crossingOutbox->pendingBytes());
    }

    public function testConcurrentOutboxProducersSerializeByteBudget(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::fail('需要 pcntl 模拟多 worker 并发写入出箱');
        }
        $sample = AuditFixture::event('100000000000000101');
        $eventBytes = strlen(AuditCanonicalJson::encode($sample->canonicalPayload()));
        $capacity = $eventBytes * 2;
        $workerCount = 3;
        $children = [];
        // fork 前必须关掉父连接，避免多个子进程继承并污染同一底层会话。
        $this->conn->close();
        for ($worker = 1; $worker <= $workerCount; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('fork outbox producer 失败');
            }
            if ($pid === 0) {
                try {
                    $conn = self::connect();
                    $outbox = new DbalAuditOutbox(
                        static fn (): Connection => $conn,
                        new DbalAuditStore($conn),
                        10,
                        100,
                        $capacity,
                    );
                    $outbox->append(AuditFixture::event((string) (100000000000000100 + $worker)));
                    $conn->close();
                    exit(0);
                } catch (AuditBufferFullException) {
                    exit(2);
                } catch (\Throwable $error) {
                    fwrite(STDERR, 'outbox producer failed: ' . $error::class . ' ' . $error->getMessage() . "\n");
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        $exitCodes = [];
        foreach ($children as $pid) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status);
            self::assertSame($pid, $waited);
            if (!is_int($status) || !pcntl_wifexited($status)) {
                throw new \RuntimeException('outbox producer 退出状态形状非法');
            }
            $exitCodes[] = pcntl_wexitstatus($status);
        }
        $this->conn = self::connect();

        sort($exitCodes);
        self::assertSame([0, 0, 2], $exitCodes);
        $outbox = new DbalAuditOutbox(
            fn (): Connection => $this->conn,
            new DbalAuditStore($this->conn),
            10,
            100,
            $capacity,
        );
        self::assertSame(2, $outbox->pendingCount());
        self::assertSame($capacity, $outbox->pendingBytes());
    }

    public function testConcurrentForkedWorkersWriteOneContinuousChain(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            self::fail('需要 pcntl 模拟多 worker 并发写链');
        }
        $workerCount = 3;
        $eventsPerWorker = 4;
        $children = [];
        // fork 前必须关掉父连接，否则子进程退出时的 SSL 收尾会污染同一个底层连接。
        $this->conn->close();
        for ($worker = 1; $worker <= $workerCount; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('fork worker 失败');
            }
            if ($pid === 0) {
                try {
                    $conn = self::connect();
                    $store = new DbalAuditStore($conn);
                    $events = [];
                    for ($index = 1; $index <= $eventsPerWorker; $index++) {
                        $events[] = AuditFixture::event((string) (100000000000000000 + $worker * 100 + $index));
                    }
                    $store->appendBatch($events);
                    $conn->close();
                    exit(0);
                } catch (\Throwable $error) {
                    $detail = $error::class . ' ' . $error->getMessage();
                    if ($error->getPrevious() instanceof \Throwable) {
                        $detail .= ' caused by ' . $error->getPrevious()::class . ' ' . $error->getPrevious()->getMessage();
                    }
                    fwrite(STDERR, 'audit worker failed: ' . $detail . "\n");
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status);
            self::assertSame($pid, $waited);
            if (!is_int($status)) {
                throw new \RuntimeException('worker 退出状态形状非法');
            }
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(0, pcntl_wexitstatus($status));
        }
        $this->conn = self::connect();

        self::assertSame($workerCount * $eventsPerWorker, self::eventCount($this->conn));
        $store = new DbalAuditStore($this->conn);
        $head = (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn), 2);
        self::assertSame($workerCount * $eventsPerWorker, $head->sequence);
    }

    public function testVerifierDetectsDisplayCopyTamperingOnRealDatabase(): void
    {
        $store = new DbalAuditStore($this->conn);
        $store->appendBatch([AuditFixture::event('100000000000000001')]);
        $this->conn->update('sand_system_audit_event', ['summary' => '副本被改'], ['chain_seq' => 1]);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('副本');
        (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn));
    }

    public function testTrustedCheckpointDetectsRollbackOnRealDatabase(): void
    {
        $store = new DbalAuditStore($this->conn);
        $checkpoints = new DbalCheckpointStore($this->conn);
        $store->appendBatch([
            AuditFixture::event('100000000000000001'),
            AuditFixture::event('100000000000000002'),
        ]);
        (new AuditChainVerifier())->verify($store, 'org:1', $checkpoints);
        $firstHash = $this->conn->fetchOne('SELECT entry_hash FROM sand_system_audit_event WHERE chain_seq = 1');
        self::assertIsString($firstHash);
        $this->conn->executeStatement('DELETE FROM sand_system_audit_event WHERE chain_seq = 2');
        $this->conn->update('sand_system_audit_chain_head', ['head_seq' => 1, 'head_hash' => $firstHash], ['chain_key' => 'org:1']);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('可信检查点');
        (new AuditChainVerifier())->verify($store, 'org:1', $checkpoints);
    }

    public function testVerifierDetectsEventsAboveRolledBackHeadOnRealDatabase(): void
    {
        $store = new DbalAuditStore($this->conn);
        $store->appendBatch([
            AuditFixture::event('100000000000000001'),
            AuditFixture::event('100000000000000002'),
        ]);
        $firstHash = $this->conn->fetchOne('SELECT entry_hash FROM sand_system_audit_event WHERE chain_seq = 1');
        self::assertIsString($firstHash);
        $this->conn->update('sand_system_audit_chain_head', ['head_seq' => 1, 'head_hash' => $firstHash], ['chain_key' => 'org:1']);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('高于当前链头');
        (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn));
    }

    public function testVerifierDetectsEventsAboveRolledBackHeadWithStaleCheckpoint(): void
    {
        $store = new DbalAuditStore($this->conn);
        $checkpoints = new DbalCheckpointStore($this->conn);
        $store->appendBatch([AuditFixture::event('100000000000000001')]);
        (new AuditChainVerifier())->verify($store, 'org:1', $checkpoints);
        $store->appendBatch([AuditFixture::event('100000000000000002')]);
        $firstHash = $this->conn->fetchOne('SELECT entry_hash FROM sand_system_audit_event WHERE chain_seq = 1');
        self::assertIsString($firstHash);
        $this->conn->update('sand_system_audit_chain_head', ['head_seq' => 1, 'head_hash' => $firstHash], ['chain_key' => 'org:1']);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('高于当前链头');
        (new AuditChainVerifier())->verify($store, 'org:1', $checkpoints);
    }

    public function testVerifierDetectsAboveHeadEventWhenOrgCopyIsTampered(): void
    {
        $store = new DbalAuditStore($this->conn);
        $store->appendBatch([
            AuditFixture::event('100000000000000001'),
            AuditFixture::event('100000000000000002'),
        ]);
        $firstHash = $this->conn->fetchOne('SELECT entry_hash FROM sand_system_audit_event WHERE chain_seq = 1');
        self::assertIsString($firstHash);
        $this->conn->executeStatement('UPDATE sand_system_audit_event SET org_id = 2 WHERE chain_key = ? AND chain_seq = 2', ['org:1']);
        $this->conn->update('sand_system_audit_chain_head', ['head_seq' => 1, 'head_hash' => $firstHash], ['chain_key' => 'org:1']);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('高于当前链头');
        (new AuditChainVerifier())->verify($store, 'org:1', new DbalCheckpointStore($this->conn));
    }

    private static function dropAuditSession(Connection $admin, Connection $audit): void
    {
        $driver = $admin->getParams()['driver'] ?? '';
        if ($driver === 'pdo_pgsql') {
            $pidValue = $audit->fetchOne('SELECT pg_backend_pid()');
            if (!is_numeric($pidValue)) {
                throw new \RuntimeException('PostgreSQL 审计连接进程号形状非法');
            }
            $pid = (int) $pidValue;
            $terminated = $admin->fetchOne('SELECT pg_terminate_backend(?)', [$pid]);
            if (!in_array($terminated, [true, 1, '1', 't'], true)) {
                throw new \RuntimeException('PostgreSQL 审计会话终止失败');
            }
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $remaining = $admin->fetchOne('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = ?', [$pid]);
                if (is_numeric($remaining) && (int) $remaining === 0) {
                    return;
                }
                usleep(50000);
            }
            throw new \RuntimeException('PostgreSQL 审计会话未在超时内退出');
        }
        if ($driver === 'pdo_mysql') {
            $audit->executeStatement('SET SESSION wait_timeout = 1');
            usleep(2300000);

            return;
        }
        throw new \InvalidArgumentException('审计集成测试只支持 PostgreSQL/MySQL');
    }

    private static function recorder(DbalAuditStore $store): AuditRecorder
    {
        $buffer = new AuditEventBuffer($store, 10, 20);
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());

        return new AuditRecorder($factory, $buffer, $store);
    }

    private static function connect(): Connection
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('缺少 SAND_TEST_DB_URL');
        }

        return DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    private static function eventCount(Connection $connection): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_event');
        if (!is_numeric($count)) {
            throw new \RuntimeException('审计事件计数形状非法');
        }

        return (int) $count;
    }
}
