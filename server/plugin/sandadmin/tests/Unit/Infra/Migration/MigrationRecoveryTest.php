<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;

/**
 * 用内存连接把故障注入在持久化意图边界：只要意图未能可靠进入 executing，
 * 后续文件 SQL 一条都不允许发出。
 */
final class MigrationRecoveryTest extends TestCase
{
    /**
     * @dataProvider durableIntentFailures
     */
    public function testNoDispatchWithoutDurableIntent(string $failureMode): void
    {
        $dir = $this->validMigrationFixture();
        $conn = new FakeMigrationConnection(failureMode: $failureMode);
        $runner = new MigrationRunner(
            $conn,
            MigrationCatalog::load(['host' => $dir]),
            new ManualRecoveryPoint('unit-recovery-point'),
            'phpunit',
        );

        try {
            $runner->upgrade();
            self::fail('意图持久化故障必须停止迁移');
        } catch (\Throwable) {
            // 本用例只关心分发边界；具体异常类型由上层 CLI 映射为基础设施或未知结果
        }

        self::assertSame(1, $conn->attemptInsertCount, '故障注入必须真实到达意图插入边界');
        self::assertSame(0, $conn->businessSqlCount, '意图未持久化前不得发送迁移文件 SQL');
    }

    /** @return iterable<string, array{string}> */
    public static function durableIntentFailures(): iterable
    {
        yield '意图插入失败' => ['insert-fails'];
        yield '意图插入结果未知' => ['insert-commit-unknown'];
        yield '转 executing 失败' => ['mark-executing-fails'];
    }

    public function testPostgresMigrationSessionPinsStandardConformingStrings(): void
    {
        $conn = new FakeMigrationConnection();
        $runner = new MigrationRunner(
            $conn,
            MigrationCatalog::load(['host' => __DIR__ . '/fixtures/migrations']),
            new ManualRecoveryPoint('unit-recovery-point'),
            'phpunit',
        );
        $method = new \ReflectionMethod(MigrationRunner::class, 'assertSupportedPlatform');
        $method->setAccessible(true);
        $method->invoke($runner);

        self::assertContains('SET standard_conforming_strings = on', $conn->statements);
    }

    /**
     * 恢复矩阵的核心判定：prepared/executing 在完整前态可 abort；prepared 不可 finalize；
     * sql_done 的 baseline 可 finalize 补记账。所有结案路径都不得重放文件 SQL。
     */
    public function testRecoveryDecisionsAndRedaction(): void
    {
        foreach (['prepared', 'executing'] as $state) {
            [$dir, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt($state);
            $runner->reconcile($attemptId, 'abort', 'unit-abort-evidence');
            $row = $conn->attemptRow($attemptId);
            self::assertIsArray($row);
            self::assertSame('aborted', $row['state'] ?? null);
            self::assertNull($row['open_slot'] ?? null);
            self::assertSame('unit-abort-evidence', $row['resolution_ref'] ?? null);
            self::assertSame(0, $conn->businessSqlCount);
            unset($dir);
        }

        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt('prepared');
        try {
            $runner->reconcile($attemptId, 'finalize', 'unit-finalize-evidence');
            self::fail('prepared 状态不得 finalize');
        } catch (\Sandadmin\Infra\Migration\Exception\MigrationConsistencyException) {
            self::assertSame('prepared', $conn->attemptRow($attemptId)['state'] ?? null);
        }
        self::assertSame(0, $conn->businessSqlCount);

        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt('sql_done', 1);
        $runner->reconcile($attemptId, 'finalize', 'unit-finalize-evidence');
        self::assertSame('succeeded', $conn->attemptRow($attemptId)['state'] ?? null);
        self::assertSame(0, $conn->businessSqlCount);

        $method = new \ReflectionMethod(MigrationCommand::class, 'sanitize');
        $sanitized = $method->invoke(
            null,
            'driver failed pgsql://migration:super-secret-pw@db.example/app password=super-secret-pw token=abc123',
        );
        self::assertIsString($sanitized);
        self::assertStringNotContainsString('super-secret-pw', $sanitized);
        self::assertStringNotContainsString('abc123', $sanitized);
        self::assertStringContainsString('[REDACTED]', $sanitized);
    }


    public function testSqlDoneAbortClosesWithReceipt(): void
    {
        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt('sql_done', 1);

        $runner->reconcile($attemptId, 'abort', 'unit-abort-evidence');

        $row = $conn->attemptRow($attemptId);
        self::assertIsArray($row);
        self::assertSame('aborted', $row['state'] ?? null);
        self::assertSame(1, $row['completed_steps'] ?? null);
        self::assertSame('unit-abort-evidence', $row['resolution_ref'] ?? null);
        self::assertSame(0, $conn->businessSqlCount);
    }

    /**
     * 会话换代或写主状态丢失都必须发生在第一条迁移 SQL 前；两个故障都不能靠后续结构碰巧完整来结案。
     *
     * @dataProvider protectedSessionFailures
     */
    public function testSessionOrWritePrimaryLossStopsBeforeMigrationSql(string $failureMode): void
    {
        $dir = $this->validMigrationFixture();
        $conn = new FakeMigrationConnection(failureMode: $failureMode);
        $runner = new MigrationRunner(
            $conn,
            MigrationCatalog::load(['host' => $dir]),
            new ManualRecoveryPoint('unit-recovery-point'),
            'phpunit',
        );

        try {
            $runner->upgrade();
            self::fail('物理会话或写主复核失败必须停止迁移');
        } catch (\Throwable $error) {
            self::assertTrue(
                str_contains($error->getMessage(), '物理会话')
                    || str_contains($error->getMessage(), '物理迁移目标')
                    || str_contains($error->getMessage(), '锁'),
                '失败原因必须指向物理会话、写主或持锁复核：' . $error->getMessage(),
            );
        }
        self::assertSame(0, $conn->businessSqlCount);
    }

    /** @return iterable<string, array{string}> */
    public static function protectedSessionFailures(): iterable
    {
        yield 'executing 后物理会话换代' => ['session-change-after-executing'];
        yield 'executing 后写主状态丢失' => ['write-primary-loss-after-executing'];
        yield 'executing 后迁移锁丢失' => ['lock-loss-after-executing'];
    }


    public function testFinalizeRechecksLockBeforeSettlement(): void
    {
        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt('sql_done', 1);
        $conn->lockHeld = false;

        try {
            $runner->reconcile($attemptId, 'finalize', 'unit-finalize-evidence');
            self::fail('结案前锁丢失必须拒绝 finalize');
        } catch (\Throwable $error) {
            self::assertStringContainsString('锁', $error->getMessage());
        }
        $row = $conn->attemptRow($attemptId);
        self::assertIsArray($row);
        self::assertSame('sql_done', $row['state'] ?? null);
        self::assertSame(1, $row['open_slot'] ?? null);
    }

    public function testFinalizeRechecksProtectedSessionImmediatelyBeforeCommit(): void
    {
        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt(
            'sql_done',
            1,
            'lock-loss-before-final-commit',
        );

        try {
            $runner->reconcile($attemptId, 'finalize', 'unit-finalize-evidence');
            self::fail('最终提交前锁丢失必须拒绝 finalize');
        } catch (\Throwable $error) {
            $cause = $error->getPrevious();
            self::assertNotNull($cause);
            self::assertStringContainsString('锁', $cause->getMessage());
        }
        self::assertSame(0, $conn->commitCount, '锁复核失败时不得提交结案事务');
    }

    public function testFinalizeCommitUnknownKeepsOpenIntentAndFailsClosed(): void
    {
        [, $conn, $runner, $attemptId] = $this->runnerWithSeededAttempt(
            'sql_done',
            1,
            'final-commit-unknown',
        );

        try {
            $runner->reconcile($attemptId, 'finalize', 'unit-finalize-evidence');
            self::fail('结案提交结果未知必须失败关闭，不得按成功返回');
        } catch (\Throwable $error) {
            self::assertStringContainsString('提交结果未知', $error->getMessage());
        }
        self::assertSame(1, $conn->commitCount);
        self::assertFalse($conn->isTransactionActive());
        $row = $conn->attemptRow($attemptId);
        self::assertIsArray($row);
        self::assertSame('sql_done', $row['state'] ?? null);
        self::assertSame(1, $row['open_slot'] ?? null);
    }

    public function testProbeTargetRejectsPostgresStandby(): void
    {
        $conn = new FakeMigrationConnection();
        $conn->isRecovery = true;

        $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
        $this->expectExceptionMessage('物理迁移目标');
        MigrationDownPolicy::probeTarget($conn, \Sandadmin\Infra\Migration\MigrationDialect::Postgres);
    }

    /** @return array{string, FakeMigrationConnection, MigrationRunner, string} */
    private function runnerWithSeededAttempt(string $state, int $completedSteps = 0, string $failureMode = ''): array
    {
        $dir = $this->validMigrationFixture();
        $catalog = MigrationCatalog::load(['host' => $dir]);
        $file = $catalog->forNamespace('host')[0];
        $schema = MigrationSchema::fromFile($dir . '/schema-contract.json', \Sandadmin\Infra\Migration\MigrationDialect::Postgres);
        $target = FakeMigrationConnection::target();
        $targetHash = self::canonicalHash($target);
        $planHash = self::canonicalHash([
            'dialect' => 'postgres',
            'target' => $target,
            'manifest' => $schema->manifestHash(),
            'items' => [[
                'namespace' => 'host',
                'version' => '0001',
                'direction' => 'up',
                'up_sha256' => $file->checksum,
                'down_sha256' => null,
            ]],
        ]);
        $attemptId = str_repeat('ab', 16);
        $conn = new FakeMigrationConnection(failureMode: $failureMode);
        $conn->seedAttempt([
            'id' => $attemptId,
            'batch_id' => str_repeat('cd', 16),
            'namespace' => 'host',
            'version' => '0001',
            'direction' => 'up',
            'operation' => 'migrate',
            'filename' => $file->name,
            'checksum' => $file->checksum,
            'up_checksum' => $file->checksum,
            'target_hash' => $targetHash,
            'manifest_hash' => $schema->manifestHash(),
            'plan_hash' => $planHash,
            'recovery_ref' => 'unit-recovery-point',
            'actor' => 'phpunit',
            'state' => $state,
            'open_slot' => 1,
            'step_count' => 1,
            'completed_steps' => $completedSteps,
            'error_code' => null,
            'resolution_ref' => null,
            'resolved_by' => null,
            'create_time' => '2026-01-01 00:00:00+00',
            'update_time' => '2026-01-01 00:00:00+00',
        ]);
        $runner = new MigrationRunner(
            $conn,
            $catalog,
            new ManualRecoveryPoint('unit-recovery-point'),
            'phpunit',
        );

        return [$dir, $conn, $runner, $attemptId];
    }

    /** @param array<string, mixed> $value */
    private static function canonicalHash(array $value): string
    {
        $canonical = self::canonicalize($value);
        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);

        return hash('sha256', $json);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    public function testRetiredHistoricalSchemaDetectsLingeringObjectAndMissingTerminal(): void
    {
        $root = dirname(__DIR__, 4) . '/database/migrations';
        foreach ([$root, $root . '/mysql'] as $dir) {
            $schema = MigrationSchema::fromFile($dir . '/schema-contract.json');
            $catalog = MigrationCatalog::load(['host' => $dir]);
            self::assertSame([], $schema->catalogProblems($catalog));

            $v14 = $schema->historicalExpectedObjects('host', '0014');
            $v15 = $schema->historicalExpectedObjects('host', '0015');
            $added = array_diff_key($v15, $v14);
            self::assertNotEmpty($added, '0015 历史终态必须包含新增对象');

            $historicalManaged = $schema->historicalManagedObjectKeys('host');
            foreach (array_keys($added) as $key) {
                self::assertContains($key, $historicalManaged);
            }

            // abort 原态核验：若库中仍残留 0015 历史表，必须检出差异而不是放行
            $actualDirty = MigrationSchema::filterRelevantObjects($v15, $historicalManaged);
            self::assertNotEmpty(MigrationSchema::diff($v14, $actualDirty));

            // finalize 终态核验：若库中停在 0014 原态缺少 0015 历史表，必须检出差异
            $actualMissing = MigrationSchema::filterRelevantObjects($v14, $historicalManaged);
            self::assertNotEmpty(MigrationSchema::diff($v15, $actualMissing));

            unset($schema, $catalog, $v14, $v15, $added, $historicalManaged, $actualDirty, $actualMissing);
        }

        // 历史变体缺失时，catalogProblems 与 historicalExpectedObjects 必须 fail-closed
        $brokenSchema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'managed_objects' => ['table:public.core_probe'],
                    'down_terminal' => [],
                    'files' => [],
                    'historical_variants' => [],
                    'versions' => [
                        '0015' => ['complete' => true, 'evidence' => 'unit-retired', 'objects' => []],
                    ],
                ],
            ],
        ]);
        $realCatalog = MigrationCatalog::load(['host' => $root]);
        $problems = $brokenSchema->catalogProblems($realCatalog);
        self::assertContains('结构清单缺少 host 的历史受管对象清单', $problems);
        self::assertContains('结构清单缺少历史 host/0015 的期望结构', $problems);
    }

    private function validMigrationFixture(): string
    {
        $dir = sys_get_temp_dir() . '/sand_migration_recovery_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $up = "-- 迁移版本（release_version）：1.0.0；兼容标记：compatible\n"
            . "CREATE TABLE business_probe (id integer);\n";
        file_put_contents($dir . '/0001_create_business_probe.sql', $up);
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'managed_objects' => ['table:public.business_probe'],
                    'down_terminal' => [],
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => '0001_create_business_probe.sql',
                                'sha256' => hash('sha256', $up),
                                'steps' => MigrationSchema::stepsForSql($up, '0001', 'up', \Sandadmin\Infra\Migration\MigrationDialect::Postgres),
                            ],
                            'down' => null,
                        ],
                    ],
                    'historical_variants' => [],
                    'versions' => [
                        '0000' => ['complete' => true, 'evidence' => 'unit-empty', 'objects' => []],
                        '0001' => ['complete' => true, 'evidence' => 'unit-terminal-not-reached', 'objects' => []],
                    ],
                ],
            ],
        ]));

        return $dir;
    }
}

/**
 * 只模拟到达第一条业务 SQL 前的控制面查询。它不是数据库替身；任何迁移文件语句
 * 都会计数并在测试断言中暴露。
 */
final class FakeMigrationConnection extends Connection
{
    public int $businessSqlCount = 0;
    public int $attemptInsertCount = 0;
    /** @var list<string> */
    public array $statements = [];
    private bool $attemptTableExists = false;
    /** @var array<string, array<string, mixed>> */
    private array $attemptRows = [];
    private bool $transactionActive = false;
    /** @var array<string, array<string, mixed>>|null */
    private ?array $transactionAttemptRows = null;
    public int $sessionId = 4242;
    public bool $isRecovery = false;
    public bool $lockHeld = true;
    public int $commitCount = 0;

    /** @param array<string, mixed> $params */
    public function __construct(
        array $params = [],
        ?Driver $driver = null,
        ?Configuration $config = null,
        private readonly string $failureMode = '',
    ) {
        if ($params !== [] || $driver instanceof Driver || $config instanceof Configuration) {
            throw new \InvalidArgumentException('内存迁移连接不接受 DBAL 连接参数');
        }
    }

    /** @return array{dialect: string, server_id: string, database: string, schema: string, database_oid: int, role: string} */
    public static function target(): array
    {
        return [
            'dialect' => 'postgres',
            'server_id' => '123456789',
            'database' => 'fake_migration_test',
            'schema' => 'public',
            'database_oid' => 42,
            'role' => 'migration_test_role',
        ];
    }

    /** @param array<string, mixed> $row */
    public function seedAttempt(array $row): void
    {
        $this->attemptTableExists = true;
        $id = $row['id'] ?? '';
        if (is_string($id)) {
            $this->attemptRows[$id] = $row;
        }
    }

    /** @return array<string, mixed>|null */
    public function attemptRow(string $id): ?array
    {
        return $this->attemptRows[$id] ?? null;
    }

    public function getDatabase(): string
    {
        return 'fake_migration_test';
    }

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new PostgreSQLPlatform();
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function close(): void
    {
    }

    public function getNativeConnection(): \PDO
    {
        static $native = null;
        if (!$native instanceof \PDO) {
            $native = new \PDO('sqlite::memory:');
        }

        return $native;
    }

    public function beginTransaction(): void
    {
        $this->transactionActive = true;
        $this->transactionAttemptRows = $this->attemptRows;
    }

    public function commit(): void
    {
        ++$this->commitCount;
        if ($this->failureMode === 'final-commit-unknown') {
            throw new \RuntimeException('injected final commit-unknown failure');
        }
        $this->transactionActive = false;
        $this->transactionAttemptRows = null;
    }

    public function rollBack(): void
    {
        if ($this->transactionAttemptRows !== null) {
            $this->attemptRows = $this->transactionAttemptRows;
        }
        $this->transactionActive = false;
        $this->transactionAttemptRows = null;
    }

    public function isTransactionActive(): bool
    {
        return $this->transactionActive;
    }

    /** @param array<string, mixed> $params */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        $value = false;
        if (str_contains($sql, 'pg_try_advisory_lock') || str_contains($sql, 'pg_advisory_unlock')) {
            $value = true;
        } elseif (str_contains($sql, 'to_regclass')) {
            $name = $params['name'] ?? '';
            if ($name === 'sand_system_migration_attempt' && $this->attemptTableExists) {
                $value = 'public.sand_system_migration_attempt';
            }
        }

        return new Result(new FakeDriverResult([[$value]]), $this);
    }

    /** @param array<string, mixed> $params */
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->statements[] = $sql;
        if (str_contains($sql, 'CREATE TABLE business_probe')) {
            ++$this->businessSqlCount;
            return 0;
        }
        if (str_contains($sql, 'CREATE TABLE sand_system_migration_attempt')) {
            $this->attemptTableExists = true;
            return 0;
        }
        if (str_contains($sql, 'INSERT INTO sand_system_migration_attempt')) {
            ++$this->attemptInsertCount;
            if ($this->failureMode === 'insert-fails') {
                throw new \RuntimeException('injected insert failure');
            }
            $id = $params['id'] ?? '';
            if (is_string($id)) {
                $this->attemptRows[$id] = $params;
            }
            if ($this->failureMode === 'insert-commit-unknown') {
                throw new \RuntimeException('injected commit-unknown failure');
            }

            return 1;
        }
        if (str_contains($sql, 'UPDATE sand_system_migration_attempt')) {
            if ($this->failureMode === 'mark-executing-fails') {
                return 0;
            }
            $id = $params['id'] ?? '';
            if (!is_string($id) || !isset($this->attemptRows[$id])) {
                return 0;
            }
            $row = $this->attemptRows[$id];
            $storedProgress = $row['completed_steps'] ?? null;
            $expectedProgress = $params['from_progress'] ?? null;
            $storedInt = is_int($storedProgress) ? $storedProgress : null;
            $expectedInt = is_int($expectedProgress) ? $expectedProgress : null;
            if (($row['state'] ?? null) !== ($params['from_state'] ?? null)
                || $storedInt === null || $expectedInt === null || $storedInt !== $expectedInt) {
                return 0;
            }
            $row['state'] = $params['to_state'] ?? $row['state'];
            $row['open_slot'] = $params['open_slot'] ?? null;
            $row['completed_steps'] = $params['to_progress'] ?? $row['completed_steps'];
            $row['resolution_ref'] = $params['resolution_ref'] ?? null;
            $row['resolved_by'] = $params['resolved_by'] ?? null;
            $this->attemptRows[$id] = $row;
            if (($params['to_state'] ?? null) === 'executing') {
                if ($this->failureMode === 'session-change-after-executing') {
                    $this->sessionId = 4243;
                }
                if ($this->failureMode === 'write-primary-loss-after-executing') {
                    $this->isRecovery = true;
                }
                if ($this->failureMode === 'lock-loss-after-executing') {
                    $this->lockHeld = false;
                }
            }
            if (($params['to_state'] ?? null) === 'succeeded'
                && $this->failureMode === 'lock-loss-before-final-commit') {
                $this->lockHeld = false;
            }

            return 1;
        }

        return 0;
    }

    /** @param array<string, mixed> $params */
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM sand_system_migration_attempt') && str_contains($query, 'WHERE id')) {
            $id = $params['id'] ?? '';

            return is_string($id) ? ($this->attemptRows[$id] ?? false) : false;
        }
        if (str_contains($query, 'current_database()')) {
            return [
                'database' => 'fake_migration_test',
                'schema' => 'public',
                'session_user' => 'migration_test_role',
                'current_user' => 'migration_test_role',
                'in_recovery' => $this->isRecovery,
                'transaction_read_only' => 'off',
            ];
        }
        if (str_contains($query, 'pg_control_system()')) {
            return ['system_identifier' => '123456789'];
        }

        return [];
    }

    /** @param array<string, mixed> $params */
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'FROM sand_system_migration_attempt') && str_contains($query, 'batch_id')) {
            return array_values($this->attemptRows);
        }

        return [];
    }

    /** @param array<string, mixed> $params */
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'pg_locks')) {
            return $this->lockHeld ? 1 : 0;
        }
        if (str_contains($query, 'pg_backend_pid()')) {
            return $this->sessionId;
        }
        if (str_contains($query, 'server_version_num')) {
            return 150000;
        }
        if (str_contains($query, 'pg_database')) {
            return 42;
        }
        if (str_contains($query, 'information_schema.columns')) {
            return $this->attemptTableExists ? 1 : 0;
        }

        return false;
    }
}

/** @internal */
final class FakeDriverResult implements \Doctrine\DBAL\Driver\Result
{
    /** @param list<list<mixed>> $rows */
    public function __construct(private array $rows)
    {
    }

    public function fetchNumeric(): array|false
    {
        return array_shift($this->rows) ?? false;
    }

    public function fetchAssociative(): array|false
    {
        $row = $this->fetchNumeric();
        if ($row === false) {
            return false;
        }

        return ['value' => $row[0] ?? null];
    }

    public function fetchOne(): mixed
    {
        $row = $this->fetchNumeric();

        return $row === false ? false : ($row[0] ?? false);
    }

    public function fetchAllNumeric(): array
    {
        $rows = $this->rows;
        $this->rows = [];

        return $rows;
    }

    public function fetchAllAssociative(): array
    {
        return array_map(static fn (array $row): array => ['value' => $row[0] ?? null], $this->fetchAllNumeric());
    }

    public function fetchFirstColumn(): array
    {
        return array_map(static fn (array $row): mixed => $row[0] ?? null, $this->fetchAllNumeric());
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    public function columnCount(): int
    {
        return 1;
    }

    public function free(): void
    {
        $this->rows = [];
    }
}
