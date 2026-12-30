<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationAttempt;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\MigrationLock;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationRetirement;
use Sandadmin\Infra\Migration\SqlStatementSplitter;
use Sandadmin\Module\Auth\AdminInitializer;

/**
 * 迁移执行器真库验证：空库 → 0001…0014、0041…最新 → 回退到 0003 → 再升级到最新；D01 退役的 0015–0040 不再执行，
 * 外加失败记账/半成品库拒绝与会话锁冲突拒绝。
 * 需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的独立空 PostgreSQL 或 MySQL 8.4，方言由 URL scheme 决定；
 * MySQL 走 migrations/mysql/ 对等迁移目录。测试另建 <库名>_migrunner 临时库
 * 跑破坏性场景，不碰共享测试库既有结构（其他集成测试约定基线已应用）。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class MigrationRunnerTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../../../database/migrations';

    private static ?string $url = null;
    private static ?string $scratchDb = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;

    private string|false $appEnvBackup = false;

    private ?string $extendedDir = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        $dbname = $params['dbname'] ?? '';
        if ($dbname === '' || preg_match('/^[a-z0-9_]+$/', $dbname) !== 1) {
            self::fail('SAND_MIGRATION_TEST_DB_URL 库名非法');
        }
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
        self::$scratchDb = $dbname;
    }

    public static function tearDownAfterClass(): void
    {
        self::$url = null;
        self::$scratchDb = null;
        self::$dialect = null;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向获授权的空 PostgreSQL 或 MySQL 8.4 临时库');
        }
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        $this->conn = DriverManager::getConnection(
            self::dbParams(self::scratchName()),
        );
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        // setUp 里 skip 时连接从未建立，不得对未初始化的连接做清理
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
        if ($this->extendedDir !== null) {
            array_map(unlink(...), glob($this->extendedDir . '/*') ?: []);
            rmdir($this->extendedDir);
            $this->extendedDir = null;
        }
    }

    public function testUpgradeDowngradeUpgradeCycle(): void
    {
        $this->resetSchema();
        $runner = $this->runner();

        $active = self::activeHostVersions();
        $report = $runner->upgrade();
        self::assertCount(count($active), $report['executed']);
        self::assertTrue($this->tableExists('sand_system_schema_migration'));
        self::assertTrue($this->tableExists('sand_system_dict_item_ref'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'collected_time'));
        self::assertTrue($this->tableExists('sand_system_id_node'));
        self::assertSame('16', $this->varcharLength('sand_system_announcement', 'level'));
        self::assertTrue($this->columnExists('sand_system_schedule', 'suspend_time'));
        self::assertTrue($this->columnExists('sand_system_session', 'sudo_until_time'));

        $report = $runner->downgrade('host', '0003');
        self::assertSame(
            self::activeVersionsDownTo('0004'),
            array_map(static fn (array $item): string => $item['version'], $report['executed']),
        );
        self::assertFalse($this->tableExists('sand_system_dict_item_ref'));
        self::assertFalse($this->tableExists('sand_system_id_node'));
        self::assertFalse($this->columnExists('sand_system_dept', 'version'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'sample_time'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'mem_used_bytes'));
        self::assertFalse($this->columnExists('sand_system_metric_sample', 'cpu_cores'));
        self::assertFalse($this->columnExists('sand_system_schedule', 'suspend_time'));
        self::assertFalse($this->columnExists('sand_system_session', 'sudo_until_time'));
        self::assertSame('8', $this->varcharLength('sand_system_announcement', 'level'));

        $report = $runner->upgrade();
        self::assertCount(count($active) - 3, $report['executed']);
        self::assertTrue($this->tableExists('sand_system_dict_item_ref'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'collected_time'));
        self::assertTrue($this->tableExists('sand_system_id_node'));
        self::assertTrue($this->columnExists('sand_system_session', 'sudo_until_time'));

        $status = $runner->status();
        self::assertSame([], $status['pending']);
        self::assertCount(count($active), $status['rows']);
        foreach ($status['rows'] as $row) {
            self::assertSame('applied', $row->status);
            self::assertSame('up', $row->direction);
        }
    }

    public function testRetiredLedgerRowsBlockDowngradeAcrossRetirementWindow(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $catalog = MigrationCatalog::load(['host' => self::migrationsDir()]);
        $ledger = new MigrationLedger($this->conn());
        foreach ($catalog->forNamespace('host') as $file) {
            if (MigrationRetirement::isRetired($file)) {
                $ledger->record($file, 'up', 'applied', $file->name, $file->checksum, 'phpunit', 0);
            }
        }

        try {
            $runner->downgrade('host', '0014');
            self::fail('D01 退役区间不得执行 down');
        } catch (MigrationException $exception) {
            self::assertStringContainsString('D01 退役迁移', $exception->getMessage());
        }
        self::assertSame(26, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version BETWEEN '0015' AND '0040' AND status = 'applied'"
        ));
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
    }

    /** @return array<string, array{?string}> 升级起点：账本里已记录的最高版本，null 为空库 */
    public static function retirementStartingPoints(): array
    {
        return ['空库' => [null], '0014' => ['0014'], '部分历史区间' => ['0025'], '完整 0040' => ['0040']];
    }

    /** @dataProvider retirementStartingPoints */
    #[\PHPUnit\Framework\Attributes\DataProvider('retirementStartingPoints')]
    public function testPostRetirementVersionsUpgradeRollbackAndRecover(?string $history): void
    {
        $this->resetSchema();
        [$catalog, $schema, $probeAlpha, $probeBeta] = $this->extendedCatalog();
        $runner = new MigrationRunner(
            $this->conn(),
            $catalog,
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            $schema,
            $this->downPolicy(),
        );
        if ($history !== null) {
            $this->installHistory($runner, $catalog, $history);
        }
        $postRetired = self::postRetirementHostVersions();
        $entry = $history === null ? [...self::versionsUp(1, 14), ...$postRetired, $probeAlpha] : [...$postRetired, $probeAlpha];

        // 中断恢复：空库批次跨过退役区间，恢复计划必须与执行计划一致。
        $attemptId = $this->upgradeThenCapture($runner, $probeAlpha, $entry);
        $this->interruptAndRecover($runner, $attemptId, $probeAlpha, 'sand_system_probe_alpha');
        $this->assertExecuted([$probeAlpha], $runner->upgrade($probeAlpha));
        $this->assertExecuted([$probeBeta], $runner->upgrade());
        $this->assertExecuted([], $runner->upgrade());
        $this->assertReadiness($catalog, true, $probeBeta, $probeBeta);

        $floor = $history ?? '0010';
        $report = $runner->downgrade('host', $floor);
        $postRetiredDown = array_reverse($postRetired);
        $this->assertExecuted($history === null ? [$probeBeta, $probeAlpha, ...$postRetiredDown, ...self::versionsDown(14, 11)] : [$probeBeta, $probeAlpha, ...$postRetiredDown], $report);
        $lowest = $this->conn()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE batch_id = :batch AND version = :version',
            ['batch' => $report['batch_id'], 'version' => $history === null ? '0011' : $postRetired[0]],
        );
        self::assertIsString($lowest);
        $runner->reconcile($lowest, 'finalize', 'integration-down-evidence');
        $this->assertReadiness($catalog, false, $history === null ? '0010' : '0014', $probeBeta);
        if ($history !== null && $history > '0014') {
            try {
                $runner->downgrade('host', '0014');
                self::fail('D01 退役区间不得执行 down');
            } catch (MigrationException $exception) {
                self::assertStringContainsString('D01 退役迁移', $exception->getMessage());
            }
        }

        $again = $history === null ? [...self::versionsUp(11, 14), ...$postRetired, $probeAlpha, $probeBeta] : [...$postRetired, $probeAlpha, $probeBeta];
        $attemptId = $this->upgradeThenCapture($runner, null, $again);
        $this->interruptAndRecover($runner, $attemptId, $probeBeta, 'sand_system_probe_beta');
        $this->assertExecuted([$probeBeta], $runner->upgrade());
        $this->assertReadiness($catalog, true, $probeBeta, $probeBeta);
        self::assertSame([], $runner->status()['pending']);
    }

    /** 退役规则生效前持久化的批次，计划摘要含 0015–0040，仍须可复核。 */
    public function testAttemptPersistedBeforeRetirementRemainsVerifiable(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $batchId = $runner->upgrade()['batch_id'];
        self::assertIsString($batchId);
        $catalog = MigrationCatalog::load(['host' => self::migrationsDir()]);
        $schema = MigrationSchema::fromFile(self::migrationsDir() . '/schema-contract.json');
        $target = MigrationDownPolicy::probeTarget($this->conn(), self::dialect());
        $template = $this->conn()->fetchAssociative(
            "SELECT * FROM sand_system_migration_attempt WHERE batch_id = :batch AND version = '0014'",
            ['batch' => $batchId],
        );
        self::assertIsArray($template);
        $targetHash = $template['target_hash'] ?? null;
        $manifestHash = $template['manifest_hash'] ?? null;
        $templatePlanHash = $template['plan_hash'] ?? null;
        $recoveryRef = $template['recovery_ref'] ?? null;
        $actor = $template['actor'] ?? null;
        $createTime = $template['create_time'] ?? null;
        $updateTime = $template['update_time'] ?? null;
        self::assertIsString($targetHash);
        self::assertIsString($manifestHash);
        self::assertIsString($templatePlanHash);
        self::assertIsString($recoveryRef);
        self::assertIsString($actor);
        self::assertIsString($createTime);
        self::assertIsString($updateTime);
        $journal = new MigrationJournal($this->conn());
        foreach ($catalog->forNamespace('host') as $file) {
            if (!MigrationRetirement::isRetired($file)) {
                continue;
            }
            // 退役规则生效前的完整升级批次会留下 0015–0040 的已结案意图；
            // 当前执行器跳过这些版本，测试按原批次边界补出这段历史证据。
            $journal->insertPrepared(new MigrationAttempt(
                bin2hex(random_bytes(16)),
                $batchId,
                'host',
                $file->version,
                'up',
                'migrate',
                $file->name,
                $file->checksum,
                $file->checksum,
                $targetHash,
                $manifestHash,
                $templatePlanHash,
                $recoveryRef,
                $actor,
                MigrationAttempt::STATE_SUCCEEDED,
                null,
                1,
                1,
                null,
                null,
                null,
                $createTime,
                $updateTime,
            ));
        }
        $planHash = (new \ReflectionMethod($runner, 'planHash'))
            ->invoke($runner, 'up', $catalog->forNamespace('host'), $schema, $target);
        $this->conn()->executeStatement(
            'UPDATE sand_system_migration_attempt SET plan_hash = :hash WHERE batch_id = :batch',
            ['hash' => $planHash, 'batch' => $batchId],
        );
        $attemptId = $this->conn()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE version = :version',
            ['version' => self::latestHostVersion()],
        );
        self::assertIsString($attemptId);

        $runner->reconcile($attemptId, 'finalize', 'integration-legacy-plan');
        self::assertSame([], $runner->status()['open_attempts']);
    }

    /** 旧制品留下的已持久化意图，跨到追加了新迁移的新制品后仍须可复核结案。 */
    public function testAttemptPersistedBeforeSchemaEvolutionRemainsVerifiable(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $batchId = $runner->upgrade()['batch_id'];
        $attemptId = $this->conn()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE batch_id = :batch AND version = :version',
            ['batch' => $batchId, 'version' => self::latestHostVersion()],
        );
        self::assertIsString($attemptId);

        [$catalog, $schema] = $this->extendedCatalog();
        $evolvedRunner = new MigrationRunner(
            $this->conn(),
            $catalog,
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            $schema,
            $this->downPolicy(),
        );
        $evolvedRunner->reconcile($attemptId, 'finalize', 'integration-evolved-schema');
        self::assertSame([], $evolvedRunner->status()['open_attempts']);
    }

    /** 退役迁移须用可信历史结构校验 abort 原态与 finalize 终态，覆盖 MySQL DDL 已提交但缺回执窗口。 */
    public function testRetiredAttemptReconcileValidatesHistoricalSchema(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade('0014');
        $catalog = MigrationCatalog::load(['host' => self::migrationsDir()]);
        $file = null;
        foreach ($catalog->forNamespace('host') as $item) {
            if ($item->version === '0015') {
                $file = $item;
                break;
            }
        }
        self::assertNotNull($file);
        $schema = MigrationSchema::fromFile(self::migrationsDir() . '/schema-contract.json');
        $target = MigrationDownPolicy::probeTarget($this->conn(), self::dialect());
        $planHash = (new \ReflectionMethod($runner, 'planHash'))
            ->invoke($runner, 'up', [$file], $schema, $target);
        $stepCount = (new \ReflectionMethod($runner, 'stepCount'))
            ->invoke($runner, $file, 'up');
        $targetHash = (new \ReflectionMethod(MigrationRunner::class, 'hashCanonical'))
            ->invoke(null, $target);
        self::assertIsString($planHash);
        self::assertIsInt($stepCount);
        self::assertIsString($targetHash);
        $newAttempt = static fn (): MigrationAttempt => MigrationAttempt::prepared(
            bin2hex(random_bytes(16)),
            'host',
            '0015',
            'up',
            'migrate',
            $file->name,
            $file->checksum,
            $file->checksum,
            $targetHash,
            $schema->manifestHash(),
            $planHash,
            'integration-retired-recovery',
            'phpunit',
            $stepCount,
            self::dialect(),
        );
        $journal = new MigrationJournal($this->conn());
        $attempt = $newAttempt();
        $journal->insertPrepared($attempt);
        $journal->markExecuting($attempt);

        // 1. 停留在 0014 原态（未建 0015 表）时，finalize 必须因历史终态结构不符被拒绝
        try {
            $runner->reconcile($attempt->id, 'finalize', 'integration-retired-finalize-missing');
            self::fail('退役迁移未满足历史终态结构时 finalize 必须拒绝');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('结构核验失败（host/0015）', $exception->getMessage());
        }
        self::assertCount(1, $runner->status()['open_attempts']);
        self::assertSame(0, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0015'"
        ));

        // 2. 模拟 DDL 已提交但回执未落库（completed_steps 仍为 0）：
        //    abort 必须发现残留的 0015 历史表并拒绝结案，保留开放意图直到真实恢复到 0014 原态。
        $native = $this->conn()->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $native->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach (SqlStatementSplitter::split($file->sql()) as $statement) {
            $native->exec($statement);
        }

        try {
            $runner->reconcile($attempt->id, 'abort', 'integration-retired-abort-dirty');
            self::fail('DDL 已提交但缺回执且尚未恢复原态时，abort 必须拒绝并保留开放意图');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('结构核验失败（host/0014）', $exception->getMessage());
        }
        self::assertCount(1, $runner->status()['open_attempts']);

        // 人工恢复原态（撤销 0015 历史表）后，abort 方可结案
        foreach (SqlStatementSplitter::split($file->downSql()) as $statement) {
            $native->exec($statement);
        }
        $runner->reconcile($attempt->id, 'abort', 'integration-retired-abort-clean');
        self::assertSame([], $runner->status()['open_attempts']);

        // 3. 再次覆盖 DDL 已提交但缺回执的终态核验：MySQL 在历史 0015 结构完整时可 finalize，
        //    PostgreSQL 仍按无独立终态事务证据规则拒绝 finalize。
        $second = $newAttempt();
        $journal->insertPrepared($second);
        $journal->markExecuting($second);
        foreach (SqlStatementSplitter::split($file->sql()) as $statement) {
            $native->exec($statement);
        }
        if (self::dialect() === MigrationDialect::Mysql) {
            $runner->reconcile($second->id, 'finalize', 'integration-retired-finalize-ok');
            self::assertSame([], $runner->status()['open_attempts']);
            self::assertSame(1, $this->countRows(
                "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0015' AND status = 'applied'"
            ));
            // 已结案后重查仍按历史终态复核
            $runner->reconcile($second->id, 'finalize', 'integration-retired-finalize-ok');
        } else {
            try {
                $runner->reconcile($second->id, 'finalize', 'integration-retired-finalize-pg');
                self::fail('PostgreSQL 非基线开放意图禁止 finalize');
            } catch (MigrationConsistencyException $exception) {
                self::assertStringContainsString('禁止 finalize', $exception->getMessage());
            }
            self::assertCount(1, $runner->status()['open_attempts']);
            foreach (SqlStatementSplitter::split($file->downSql()) as $statement) {
                $native->exec($statement);
            }
            $runner->reconcile($second->id, 'abort', 'integration-retired-abort-pg');
            self::assertSame([], $runner->status()['open_attempts']);
        }
    }

    /**
     * 真实宿主迁移加两份探针迁移，结构清单按本库实测探针补齐。
     *
     * @return array{MigrationCatalog, MigrationSchema, string, string}
     */
    private function extendedCatalog(): array
    {
        $dir = sys_get_temp_dir() . '/sand-retire-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->extendedDir = $dir;
        foreach (glob(self::migrationsDir() . '/*.sql') ?: [] as $path) {
            copy($path, $dir . '/' . basename($path));
        }
        $latest = self::latestHostVersion();
        $probeAlpha = sprintf('%04d', (int) $latest + 1);
        $probeBeta = sprintf('%04d', (int) $latest + 2);
        $probes = [$probeAlpha => 'sand_system_probe_alpha', $probeBeta => 'sand_system_probe_beta'];
        foreach ($probes as $version => $table) {
            $header = "-- 迁移版本（release_version）：1.2.0\n";
            file_put_contents("{$dir}/{$version}_add_{$table}.sql", $header . "CREATE TABLE {$table} (id INT NOT NULL PRIMARY KEY);\n");
            file_put_contents("{$dir}/{$version}_add_{$table}.down.sql", $header . "DROP TABLE {$table};\n");
        }
        $catalog = MigrationCatalog::load(['host' => $dir]);
        $document = MigrationSchema::fromFile(self::migrationsDir() . '/schema-contract.json')->document();
        $namespaces = $document['namespaces'];
        self::assertIsArray($namespaces);
        $host = $namespaces['host'];
        self::assertIsArray($host);
        ['versions' => $versions, 'managed_objects' => $managed, 'down_terminal' => $downTerminal, 'files' => $files] = $host;
        self::assertIsArray($versions);
        self::assertIsArray($managed);
        self::assertIsArray($downTerminal);
        self::assertIsArray($files);
        $boundary = $versions[$latest];
        self::assertIsArray($boundary);
        $objects = $boundary['objects'];
        self::assertIsArray($objects);
        foreach ($catalog->forNamespace('host') as $file) {
            if (!isset($probes[$file->version])) {
                continue;
            }
            $before = MigrationSchema::probeObjects($this->conn(), self::dialect());
            $this->conn()->executeStatement(trim($file->sql()));
            $added = array_diff_key(MigrationSchema::probeObjects($this->conn(), self::dialect()), $before);
            $this->conn()->executeStatement('DROP TABLE ' . $probes[$file->version]);
            $objects = [...$objects, ...$added];
            $managed = [...$managed, ...array_keys($added)];
            $versions[$file->version] = ['complete' => true, 'evidence' => 'phpunit', 'objects' => $objects];
            $downTerminal[$file->version] = str_pad((string) ((int) $file->version - 1), 4, '0', STR_PAD_LEFT);
            $files[$file->version] = [
                'up' => [
                    'name' => $file->name,
                    'sha256' => $file->checksum,
                    'steps' => MigrationSchema::stepsForSql($file->sql(), $file->version, 'up', self::dialect()),
                ],
                'down' => [
                    'name' => $file->downName,
                    'sha256' => $file->downChecksum(),
                    'steps' => MigrationSchema::stepsForSql($file->downSql(), $file->version, 'down', self::dialect()),
                ],
            ];
        }
        $namespaces['host'] = ['versions' => $versions, 'managed_objects' => $managed, 'down_terminal' => $downTerminal, 'files' => $files] + $host;
        $document['namespaces'] = $namespaces;

        return [$catalog, MigrationSchema::fromDocument($document), $probeAlpha, $probeBeta];
    }

    /** 复现退役前装出的库：执行冻结 SQL 并记账到指定版本。 */
    private function installHistory(MigrationRunner $runner, MigrationCatalog $catalog, string $through): void
    {
        $runner->upgrade('0014');
        $native = $this->conn()->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $ledger = new MigrationLedger($this->conn());
        foreach ($catalog->forNamespace('host') as $file) {
            if (!MigrationRetirement::isRetired($file) || $file->version > $through) {
                continue;
            }
            foreach (SqlStatementSplitter::split($file->sql()) as $statement) {
                $native->exec($statement);
            }
            $ledger->record($file, 'up', 'applied', $file->name, $file->checksum, 'phpunit', 0);
        }
    }

    /** @param list<string> $expected */
    private function upgradeThenCapture(MigrationRunner $runner, ?string $to, array $expected): string
    {
        $report = $runner->upgrade($to);
        $this->assertExecuted($expected, $report);
        $id = $this->conn()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE batch_id = :batch AND version = :version',
            ['batch' => $report['batch_id'], 'version' => $expected[count($expected) - 1]],
        );
        self::assertIsString($id);

        return $id;
    }

    /** 模拟最后一步结案前中断：MySQL 先按证据 finalize，两库都验证恢复原结构后 abort。 */
    private function interruptAndRecover(MigrationRunner $runner, string $attemptId, string $version, string $table): void
    {
        $interrupt = function (string $state) use ($attemptId, $version): void {
            $this->conn()->executeStatement(
                "DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = :version",
                ['version' => $version],
            );
            $this->conn()->executeStatement(
                'UPDATE sand_system_migration_attempt SET state = :state, open_slot = 1 WHERE id = :id',
                ['state' => $state, 'id' => $attemptId],
            );
        };
        if (self::dialect() === MigrationDialect::Mysql) {
            $interrupt('sql_done');
            $runner->reconcile($attemptId, 'finalize', 'integration-finalize-evidence');
            self::assertSame([], $runner->status()['open_attempts']);
        }
        $interrupt('executing');
        $this->conn()->executeStatement('DROP TABLE ' . $table);
        $runner->reconcile($attemptId, 'abort', 'integration-abort-evidence');
        self::assertSame([], $runner->status()['open_attempts']);
    }

    /**
     * @param list<string> $expected
     * @param array{executed: list<array{version: string}>} $report
     */
    private function assertExecuted(array $expected, array $report): void
    {
        self::assertSame($expected, array_column($report['executed'], 'version'));
    }

    private function assertReadiness(MigrationCatalog $catalog, bool $ready, string $current, string $expected): void
    {
        $database = new ProcessDatabase(['url' => self::$url, 'connect_timeout' => 2]);
        $database->beginUse();
        $status = ReadinessChecker::migrationStatus($database, $catalog);
        $database->close();
        self::assertSame($ready, $status['ok']);
        self::assertSame($current, $status['current']);
        self::assertSame($expected, $status['expected']);
    }

    public function testReleasedIdNodeRowBlocksDown(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $owner = str_repeat('o', 32);
        $tokenHex = str_repeat('61', 32);
        if (self::dialect() === MigrationDialect::Mysql) {
            $this->conn()->executeStatement(
                "INSERT INTO sand_system_id_node"
                . " (node_id, deployment_key, allocation_mode, owner_id, lease_token,"
                . " lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time)"
                . " VALUES (1, 'integration-deployment', 'lease', :owner, UNHEX(:token_hex),"
                . " '2026-01-01 00:00:02.000', '2026-01-01 00:00:01.000', '2026-01-01 00:00:01.000',"
                . " '2026-01-01 00:00:00.000', '2026-01-01 00:00:00.000')",
                ['owner' => $owner, 'token_hex' => $tokenHex],
            );
            $this->conn()->executeStatement(
                "UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL,"
                . " lease_expire_time = NULL, heartbeat_time = NULL WHERE node_id = 1"
            );
        } else {
            $this->conn()->executeStatement(
                "INSERT INTO sand_system_id_node"
                . " (node_id, deployment_key, allocation_mode, owner_id, lease_token,"
                . " lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time)"
                . " VALUES (1, 'integration-deployment', 'lease', :owner, decode(:token_hex, 'hex'),"
                . " '2026-01-01 00:00:02.000+00', '2026-01-01 00:00:01.000+00', '2026-01-01 00:00:01.000+00',"
                . " '2026-01-01 00:00:00.000+00', '2026-01-01 00:00:00.000+00')",
                ['owner' => $owner, 'token_hex' => $tokenHex],
            );
            $this->conn()->executeStatement(
                "UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL,"
                . " lease_expire_time = NULL, heartbeat_time = NULL WHERE node_id = 1"
            );
        }

        try {
            $runner->downgrade('host', '0007');
            self::fail('已释放的节点永久行必须阻断 0008 down');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('0008', $exception->getMessage());
        }
        self::assertTrue($this->tableExists('sand_system_id_node'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_id_node'));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008' AND status = 'applied'"
        ));
    }

    public function testLatestUpgradeAndDiagnoseRejectLiveSchemaDrift(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $this->conn()->executeStatement('DROP TABLE sand_system_id_node');

        try {
            $runner->upgrade();
            self::fail('账本最新但节点表缺失时必须拒绝 upgrade');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('结构核验失败', $exception->getMessage());
        }
        $problemText = self::collectProblemText($runner->diagnose());
        self::assertStringContainsString('sand_system_id_node', $problemText);
    }

    public function testSqlDoneAbortRequiresRestoredOriginalBoundary(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade('0008');
        $attempt = $this->conn()->fetchAssociative(
            "SELECT id FROM sand_system_migration_attempt WHERE version = '0008' AND direction = 'up'"
        );
        self::assertIsArray($attempt);
        self::assertIsString($attempt['id'] ?? null);
        $attemptId = $attempt['id'];
        $this->conn()->executeStatement(
            "DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008'"
        );
        $this->conn()->executeStatement(
            "UPDATE sand_system_migration_attempt SET state = 'sql_done', open_slot = 1 WHERE id = :id",
            ['id' => $attemptId],
        );

        try {
            $runner->reconcile($attemptId, 'abort', 'integration-abort-evidence');
            self::fail('0008 终态结构仍在时 sql_done 不得直接 abort');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('结构核验失败', $exception->getMessage());
        }
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertStringContainsString('开放意图原边界', self::collectProblemText($runner->diagnose()));

        $this->conn()->executeStatement('DROP TABLE sand_system_id_node');
        $runner->reconcile($attemptId, 'abort', 'integration-abort-evidence');
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_migration_attempt WHERE state = 'aborted' AND resolution_ref = 'integration-abort-evidence'"
        ));
    }


    public function testLegacyBaselineAdoptionAndContinuation(): void
    {
        $this->resetSchema();
        $this->installLegacyBaseline();

        $runner = $this->runner();
        $runner->adoptLegacyBaseline('integration-baseline-recovery', 'integration-baseline-evidence');
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0001' AND status = 'applied'"
        ));

        $report = $runner->upgrade();
        self::assertCount(count(self::activeHostVersions()) - 1, $report['executed']);
        self::assertTrue($this->tableExists('sand_system_dict_item_ref'));
    }

    public function testInterruptedBaselineAdoptionCanFinalizeOrAbort(): void
    {
        $template = $this->createAdoptionTemplate();

        $this->resetSchema();
        $this->installLegacyBaseline();
        $attemptId = $this->seedInterruptedAdoption($template);
        $runner = $this->runner();
        $runner->reconcile($attemptId, 'finalize', 'integration-adoption-finalize');
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0001' AND status = 'applied'"
        ));

        $this->resetSchema();
        $this->installLegacyBaseline();
        $attemptId = $this->seedInterruptedAdoption($template);
        if (self::dialect() === MigrationDialect::Mysql) {
            (new MigrationLedger($this->conn()))->upgradeLegacyShape();
        }
        $runner = $this->runner();
        $runner->reconcile($attemptId, 'abort', 'integration-adoption-abort');
        $runner->reconcile($attemptId, 'abort', 'integration-adoption-abort');
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_migration_attempt WHERE state = 'aborted' AND resolution_ref = 'integration-adoption-abort'"
        ));

        $runner->adoptLegacyBaseline('integration-baseline-recovery', 'integration-baseline-evidence');
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0001' AND status = 'applied'"
        ));

        $this->resetSchema();
        $this->installLegacyBaseline();
        $attemptId = $this->seedInterruptedAdoption($template, false);
        $runner = $this->runner();
        $runner->reconcile($attemptId, 'abort', 'integration-prepared-abort');
        $runner->reconcile($attemptId, 'abort', 'integration-prepared-abort');
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_migration_attempt WHERE state = 'aborted' AND resolution_ref = 'integration-prepared-abort'"
        ));

        $this->conn()->executeStatement(
            "INSERT INTO sand_system_schema_migration (version, checksum, release_version) VALUES ('0001', :checksum, '1.0.0')",
            ['checksum' => str_repeat('0', 64)],
        );
        try {
            $runner->reconcile($attemptId, 'abort', 'integration-prepared-abort');
            self::fail('旧账本变非空后，重复 abort 不得确认原边界');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('原账本边界', $exception->getMessage());
        }
        $this->conn()->executeStatement("DELETE FROM sand_system_schema_migration WHERE version = '0001'");
        $this->conn()->executeStatement('DROP TABLE sand_system_schema_migration');
        try {
            $runner->reconcile($attemptId, 'abort', 'integration-prepared-abort');
            self::fail('账本缺失后，重复 abort 不得确认原边界');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('原账本边界', $exception->getMessage());
        }
    }

    public function testFailedMigrationLeavesFailedRowAndBlocksNextRun(): void
    {
        $this->resetSchema();
        $dir = sys_get_temp_dir() . '/sand_migration_bad_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents(
            $dir . '/0001_broken_table.sql',
            "-- 迁移版本（release_version）：9.9.9；兼容标记：breaking\n"
            . "CREATE TABLE broken syntax error;\n",
        );
        file_put_contents(
            $dir . '/0001_broken_table.down.sql',
            "-- bad 命名空间测试占位 down；up 语法错误时不会执行\n",
        );
        $upBytes = (string) file_get_contents($dir . '/0001_broken_table.sql');
        $downBytes = (string) file_get_contents($dir . '/0001_broken_table.down.sql');
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical([
            'format_version' => 1,
            'dialect' => self::dialect()->value,
            'namespaces' => [
                'bad' => [
                    'managed_objects' => [self::dialect() === MigrationDialect::Mysql ? 'table:mysql.broken' : 'table:public.broken'],
                    'down_terminal' => ['0001' => '0000'],
                    'files' => [
                        '0001' => [
                            'up' => [
                                'name' => '0001_broken_table.sql',
                                'sha256' => hash('sha256', $upBytes),
                                'steps' => MigrationSchema::stepsForSql($upBytes, '0001', 'up', self::dialect()),
                            ],
                            'down' => [
                                'name' => '0001_broken_table.down.sql',
                                'sha256' => hash('sha256', $downBytes),
                                'steps' => [],
                            ],
                        ],
                    ],
                    'historical_variants' => [],
                    'versions' => [
                        '0000' => ['complete' => true, 'evidence' => 'test-empty-boundary', 'objects' => []],
                        '0001' => ['complete' => true, 'evidence' => 'test-broken-never-reaches-terminal', 'objects' => []],
                    ],
                ],
            ],
        ]));
        $runner = new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['bad' => $dir]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            null,
            self::downPolicy(),
        );

        try {
            $runner->upgrade();
            self::fail('坏迁移应抛出 MigrationFailedException');
        } catch (MigrationFailedException $exception) {
            // DDL 事务能力两边不同，失败文案必须按各自方言如实表述：
            // PG 整体回滚；MySQL 逐语句隐式提交、明示半成品风险
            $expectedMessage = self::dialect() === MigrationDialect::Mysql ? '开放迁移意图已保留' : '开放意图已保留';
            self::assertStringContainsString($expectedMessage, $exception->getMessage());
        }
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        $expectedErrorCode = self::dialect() === MigrationDialect::Mysql
            ? 'SQL_OR_CONFIRMATION_UNKNOWN'
            : 'SQL_OR_TERMINAL_COMMIT_UNKNOWN';
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_migration_attempt WHERE error_code = '{$expectedErrorCode}'"
        ));

        $replayed = false;
        try {
            $runner->upgrade();
        } catch (MigrationConsistencyException) {
            $replayed = true;
        }
        self::assertTrue($replayed, '开放意图未结案时普通 upgrade 必须零重放并拒绝');
        self::assertSame(4, MigrationCommand::execute(
            ['migrate.php', 'status', '--dsn=' . (string) self::$url],
            dirname(__DIR__, 6),
        ));
        self::assertSame(4, MigrationCommand::execute(
            ['migrate.php', 'diagnose', '--dsn=' . (string) self::$url],
            dirname(__DIR__, 6),
        ));

        $attemptId = $this->conn()->fetchOne(
            'SELECT id FROM sand_system_migration_attempt WHERE open_slot = 1'
        );
        self::assertIsString($attemptId);
        $runner->reconcile($attemptId, 'abort', 'integration-abort-evidence');
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        $expectedCompletedSteps = self::dialect() === MigrationDialect::Mysql ? 1 : 0;
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_migration_attempt WHERE state = 'aborted' AND completed_steps = {$expectedCompletedSteps}"
        ));
    }


    public function testAuditorPermissionReconciliationCoversExistingInstances(): void
    {
        $this->resetSchema();
        $this->runner()->upgrade('0001');
        $this->conn()->executeStatement(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (?, ?, ?, ?, TRUE, FALSE, ?)',
            ['只读审计员', 'audit_readonly', '存量实例', 'all', 1],
        );
        $roleId = $this->conn()->fetchOne("SELECT id FROM sand_system_role WHERE code = 'audit_readonly'");
        self::assertIsNumeric($roleId);
        $this->conn()->insert('sand_system_role_permission', [
            'role_id' => (int) $roleId,
            'permission_code' => 'system:user:index',
        ]);

        (new AdminInitializer($this->conn()))->reconcileAuditorPermissions();
        (new AdminInitializer($this->conn()))->reconcileAuditorPermissions();

        self::assertSame(
            [PermissionRegistry::AUDIT_LOG_INDEX, PermissionRegistry::LOGIN_LOG_INDEX, 'system:user:index'],
            $this->conn()->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [(int) $roleId],
            ),
        );
    }

    public function testSqlDoneFinalizeMatchesDialectReceiptContract(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade('0007');

        $attempt = $this->conn()->fetchAssociative(
            "SELECT id, step_count FROM sand_system_migration_attempt WHERE version = '0007' AND direction = 'up'"
        );
        self::assertIsArray($attempt);
        self::assertIsString($attempt['id'] ?? null);
        self::assertTrue(is_int($attempt['step_count'] ?? null) || is_string($attempt['step_count'] ?? null));
        $attemptId = $attempt['id'];
        $stepCount = (int) $attempt['step_count'];
        $this->conn()->executeStatement(
            "DELETE FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0007'"
        );
        $this->conn()->executeStatement(
            "UPDATE sand_system_migration_attempt SET state = 'executing', open_slot = 1, completed_steps = :steps WHERE id = :id",
            ['steps' => $stepCount - 1, 'id' => $attemptId],
        );

        try {
            $runner->reconcile($attemptId, 'finalize', 'integration-finalize-evidence');
            self::fail('0007 缺最后一条 DML 回执时 finalize 必须拒绝');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('0007 缺少 DML 回执', $exception->getMessage());
        }
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));

        $this->conn()->executeStatement(
            'UPDATE sand_system_migration_attempt SET completed_steps = :steps WHERE id = :id',
            ['steps' => $stepCount, 'id' => $attemptId],
        );
        if (self::dialect() === MigrationDialect::Postgres) {
            try {
                $runner->reconcile($attemptId, 'finalize', 'integration-finalize-evidence');
                self::fail('PostgreSQL 非基线开放意图没有可独立补记的终态事务证据，finalize 必须拒绝');
            } catch (MigrationConsistencyException $exception) {
                self::assertStringContainsString('PostgreSQL 开放意图没有可单独补记账的终态事务证据', $exception->getMessage());
            }
            self::assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
            ));

            return;
        }

        $runner->reconcile($attemptId, 'finalize', 'integration-finalize-evidence');
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0007' AND status = 'applied'"
        ));
    }


    public function testReleasedIdNodeRowBlocksDownBeforeAnyIntent(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $owner = str_repeat('o', 32);
        $tokenHex = str_repeat('61', 32);
        if (self::dialect() === MigrationDialect::Mysql) {
            $this->conn()->executeStatement(
                "INSERT INTO sand_system_id_node"
                . " (node_id, deployment_key, allocation_mode, owner_id, lease_token,"
                . " lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time)"
                . " VALUES (1, 'integration-deployment', 'lease', :owner, UNHEX(:token_hex),"
                . " '2026-01-01 00:00:02.000', '2026-01-01 00:00:01.000', '2026-01-01 00:00:01.000',"
                . " '2026-01-01 00:00:00.000', '2026-01-01 00:00:00.000')",
                ['owner' => $owner, 'token_hex' => $tokenHex],
            );
        } else {
            $this->conn()->executeStatement(
                "INSERT INTO sand_system_id_node"
                . " (node_id, deployment_key, allocation_mode, owner_id, lease_token,"
                . " lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time)"
                . " VALUES (1, 'integration-deployment', 'lease', :owner, decode(:token_hex, 'hex'),"
                . " '2026-01-01 00:00:02.000+00', '2026-01-01 00:00:01.000+00', '2026-01-01 00:00:01.000+00',"
                . " '2026-01-01 00:00:00.000+00', '2026-01-01 00:00:00.000+00')",
                ['owner' => $owner, 'token_hex' => $tokenHex],
            );
        }
        $this->conn()->executeStatement(
            "UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL,"
            . " lease_expire_time = NULL, heartbeat_time = NULL WHERE node_id = 1"
        );

        try {
            $runner->downgrade('host', '0007');
            self::fail('0008 节点永久行必须阻断 down');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('0008 down 预检失败', $exception->getMessage());
        }
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008' AND status = 'applied'"
        ));
    }


    public function testIdNodeDownRejectsIdleConsumerSession(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        // 先正常回退到 0008 让它成为最新 applied，再把 0008 down 单独暴露给消费者阻断场景
        $rollback = $runner->downgrade('host', '0008');
        self::assertSame(
            self::activeVersionsDownTo('0009'),
            array_map(static fn (array $item): string => $item['version'], $rollback['executed']),
        );
        $consumer = DriverManager::getConnection(self::dbParams(self::scratchName()));
        $consumer->fetchOne('SELECT 1');

        try {
            $runner->downgrade('host', '0007');
            self::fail('空闲但存活的同库消费者会话必须阻断 0008 down');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('消费者', $exception->getMessage());
        } finally {
            $consumer->close();
        }
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));

        $report = $runner->downgrade('host', '0007');
        self::assertSame(['0008'], array_map(static fn (array $item): string => $item['version'], $report['executed']));
        self::assertFalse($this->tableExists('sand_system_id_node'));
    }


    public function testOuterTransactionIsRejectedBeforeLockOrIntent(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $this->conn()->beginTransaction();
        try {
            try {
                $runner->upgrade();
                self::fail('已有外层事务必须拒绝迁移');
            } catch (MigrationConsistencyException $exception) {
                self::assertStringContainsString('外层事务', $exception->getMessage());
            }
        } finally {
            if ($this->conn()->isTransactionActive()) {
                $this->conn()->rollBack();
            }
        }
        self::assertFalse($this->tableExists('sand_system_migration_attempt'));
    }

    public function testLockConflictRefusesWithoutQueuing(): void
    {
        $this->resetSchema();
        $runner = $this->runner();

        $holder = DriverManager::getConnection(
            self::dbParams(self::scratchName()),
        );
        if (self::dialect() === MigrationDialect::Mysql) {
            // MySQL 命名锁全实例共享，锁名由 MigrationLock 按库名派生，不是整数键
            $holder->executeStatement('SELECT GET_LOCK(:name, 0)', [
                'name' => MigrationLock::mysqlLockName(self::scratchName()),
            ]);
        } else {
            $holder->executeStatement('SELECT pg_advisory_lock(:key)', ['key' => $runner->lockKey()]);
        }
        try {
            $this->expectException(MigrationBusyException::class);
            $runner->upgrade();
        } finally {
            $holder->close();
        }
    }

    public function testDowngradeBeyondBaselineIsRefused(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade('0003');

        $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
        $this->expectExceptionMessage('没有回退文件');
        $runner->downgrade('host', '0001');
    }


    public function testReadOnlyStatusDoesNotCreateControlObjects(): void
    {
        $this->resetSchema();
        $before = MigrationSchema::probeObjects($this->conn(), self::dialect());
        $status = $this->runner()->status();
        $after = MigrationSchema::probeObjects($this->conn(), self::dialect());

        self::assertCount(count(self::activeHostVersions()), $status['pending']);
        self::assertSame([], $status['open_attempts']);
        self::assertSame($before, $after);
        self::assertFalse($this->tableExists('sand_system_migration_attempt'));
        self::assertFalse($this->tableExists('sand_system_schema_migration'));
    }

    public function testProbeHonorsDocumentedMinimumIdentityAccess(): void
    {
        $role = 'mig_probe_' . bin2hex(random_bytes(4));
        $password = 'probe_' . bin2hex(random_bytes(8));
        $params = self::dbParams(self::scratchName());
        if (self::dialect() === MigrationDialect::Mysql) {
            $params['user'] = $role;
            $params['password'] = $password;
            $database = $params['dbname'] ?? null;
            self::assertIsString($database);
            $probeConn = null;
            try {
                $this->conn()->executeStatement("CREATE USER '{$role}'@'%' IDENTIFIED BY '{$password}'");
                $this->conn()->executeStatement("GRANT SELECT ON `{$database}`.* TO '{$role}'@'%'");
                $probeConn = DriverManager::getConnection($params);
                $target = MigrationDownPolicy::probeTarget($probeConn, self::dialect());
                self::assertSame('mysql', $target['dialect']);
                self::assertSame($database, $target['database']);
                self::assertStringStartsWith($role . '@', (string) $target['role']);
                self::assertNotSame('', (string) $target['server_id']);
            } finally {
                if ($probeConn instanceof Connection) {
                    $probeConn->close();
                }
                $this->conn()->executeStatement("DROP USER IF EXISTS '{$role}'@'%'");
            }

            return;
        }

        $publicProbe = $this->conn()->fetchOne(
            "SELECT has_function_privilege('public', 'pg_control_system()', 'EXECUTE')"
        );
        $hadPublicProbe = in_array($publicProbe, [true, 't', 1, '1'], true);
        $this->conn()->executeStatement("CREATE ROLE {$role} LOGIN PASSWORD '{$password}'");
        $this->conn()->executeStatement("GRANT USAGE, CREATE ON SCHEMA public TO {$role}");
        $this->conn()->executeStatement('REVOKE EXECUTE ON FUNCTION pg_control_system() FROM PUBLIC');
        $params['user'] = $role;
        $params['password'] = $password;
        $probeConn = null;
        try {
            $probeConn = DriverManager::getConnection($params);
            try {
                MigrationDownPolicy::probeTarget($probeConn, self::dialect());
                self::fail('未授权角色读取 system_identifier 必须失败');
            } catch (MigrationException $exception) {
                self::assertStringContainsString('GRANT EXECUTE ON FUNCTION pg_control_system()', $exception->getMessage());
            }

            $this->conn()->executeStatement("GRANT EXECUTE ON FUNCTION pg_control_system() TO {$role}");
            $target = MigrationDownPolicy::probeTarget($probeConn, self::dialect());
            self::assertSame($role, $target['role']);
        } finally {
            if ($probeConn instanceof Connection) {
                $probeConn->close();
            }
            $this->conn()->executeStatement("REVOKE EXECUTE ON FUNCTION pg_control_system() FROM {$role}");
            $this->conn()->executeStatement("REVOKE USAGE, CREATE ON SCHEMA public FROM {$role}");
            if ($hadPublicProbe) {
                $this->conn()->executeStatement('GRANT EXECUTE ON FUNCTION pg_control_system() TO PUBLIC');
            } else {
                $this->conn()->executeStatement('REVOKE EXECUTE ON FUNCTION pg_control_system() FROM PUBLIC');
            }
            $this->conn()->executeStatement("DROP ROLE {$role}");
        }
    }

    public function testUnknownLedgerShapeDiagnoseFailsClosed(): void
    {
        $this->resetSchema();
        $this->conn()->executeStatement('CREATE TABLE sand_system_schema_migration (version varchar(128) PRIMARY KEY)');

        ob_start();
        $exit = MigrationCommand::execute(
            ['migrate.php', 'diagnose', '--dsn=' . (string) self::$url],
            dirname(__DIR__, 6),
        );
        $output = ob_get_clean();

        self::assertSame(4, $exit);
        self::assertIsString($output);
        self::assertStringContainsString('主账本形状未知', $output);
    }

    public function testDamagedLegacyBaselineDiagnoseFailsClosed(): void
    {
        $this->resetSchema();
        $this->installLegacyBaseline();
        $this->conn()->executeStatement('DROP TABLE sand_system_login_log');

        ob_start();
        $exit = MigrationCommand::execute(
            ['migrate.php', 'diagnose', '--dsn=' . (string) self::$url],
            dirname(__DIR__, 6),
        );
        $output = ob_get_clean();

        self::assertSame(4, $exit);
        self::assertIsString($output);
        self::assertStringContainsString('sand_system_login_log', $output);
    }

    public function testNonemptyLegacyLedgerBlocksOrdinaryUpgradeBeforeAnyIntent(): void
    {
        $this->resetSchema();
        $this->installLegacyBaseline();
        $diagnosis = $this->runner()->diagnose();
        self::assertSame('legacy', $diagnosis['ledger_shape']);
        self::assertSame([], $diagnosis['rows']);
        $this->conn()->executeStatement(
            "INSERT INTO sand_system_schema_migration (version, checksum, release_version) VALUES ('0001', :checksum, '1.0.0')",
            ['checksum' => str_repeat('0', 64)],
        );
        self::assertStringContainsString('旧形账本非空', self::collectProblemText($this->runner()->diagnose()));

        try {
            $this->runner()->upgrade();
            self::fail('非空旧账本必须阻断普通 upgrade');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('旧形账本', $exception->getMessage());
        }
        self::assertFalse($this->tableExists('sand_system_migration_attempt'));
    }

    public function testPartialBaselineShapeBlocksBeforeAnyIntent(): void
    {
        $this->resetSchema();
        $this->conn()->executeStatement('CREATE TABLE sand_system_orphan_partial (id int)');

        try {
            $this->runner()->upgrade();
            self::fail('0000 边界出现未登记 sand_system_* 半成品对象时必须阻断');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('0000 边界存在未登记的宿主对象', $exception->getMessage());
        }
        self::assertFalse($this->tableExists('sand_system_migration_attempt'));
    }

    public function testDownDataPreflightBlocksWholeBatchBeforeAnyIntent(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $this->conn()->executeStatement(
            "INSERT INTO sand_system_announcement (title, content, scope, level, pinned, state, published_time)"
            . " VALUES ('down-preflight', 'x', 'all', 'important', false, 'draft', NULL)"
        );

        try {
            $runner->downgrade('host', '0003');
            self::fail('0004 down 数据预检失败必须阻断整批');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('0004 down 预检失败', $exception->getMessage());
        }
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0007' AND status = 'applied'"
        ));
    }

    public function testTamperedDownChecksumBlocksBeforeAnyIntent(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();
        $source = self::migrationsDir();
        $copy = sys_get_temp_dir() . '/sand_migration_tampered_' . bin2hex(random_bytes(6));
        mkdir($copy, 0700, true);
        foreach (scandir($source) ?: [] as $name) {
            if (is_file($source . '/' . $name)) {
                copy($source . '/' . $name, $copy . '/' . $name);
            }
        }
        foreach (glob($copy . '/*.down.sql') ?: [] as $downFile) {
            file_put_contents($downFile, (string) file_get_contents($downFile) . "\n-- tampered\n");
            break;
        }
        $tamperedRunner = new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['host' => $copy]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            null,
            $this->downPolicy(),
        );

        try {
            $tamperedRunner->downgrade('host', '0003');
            self::fail('down 文件摘要被篡改时必须阻断');
        } catch (MigrationConsistencyException $exception) {
            self::assertStringContainsString('结构清单核验失败', $exception->getMessage());
        }
        self::assertSame(0, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1'
        ));
    }

    /** @param array<string, mixed> $diagnosis */
    private static function collectProblemText(array $diagnosis): string
    {
        $problems = $diagnosis['schema_problems'] ?? [];
        if (!is_array($problems)) {
            return '';
        }
        $text = '';
        foreach ($problems as $problem) {
            if (is_string($problem)) {
                $text .= $problem . "\n";
            }
        }

        return $text;
    }

    /** @return array<string, mixed> */
    private function createAdoptionTemplate(): array
    {
        $this->resetSchema();
        $this->installLegacyBaseline();
        $this->runner()->adoptLegacyBaseline('integration-baseline-recovery', 'integration-baseline-evidence');
        $row = $this->conn()->fetchAssociative(
            "SELECT * FROM sand_system_migration_attempt WHERE operation = 'adopt_baseline'"
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @param array<string, mixed> $template */
    private function seedInterruptedAdoption(array $template, bool $shouldExecute = true): string
    {
        $batchId = $template['batch_id'] ?? null;
        $filename = $template['filename'] ?? null;
        $checksum = $template['checksum'] ?? null;
        $upChecksum = $template['up_checksum'] ?? null;
        $targetHash = $template['target_hash'] ?? null;
        $manifestHash = $template['manifest_hash'] ?? null;
        $planHash = $template['plan_hash'] ?? null;
        $recoveryRef = $template['recovery_ref'] ?? null;
        $actor = $template['actor'] ?? null;
        $stepCount = $template['step_count'] ?? null;
        self::assertIsString($batchId);
        self::assertIsString($filename);
        self::assertIsString($checksum);
        self::assertIsString($upChecksum);
        self::assertIsString($targetHash);
        self::assertIsString($manifestHash);
        self::assertIsString($planHash);
        self::assertIsString($recoveryRef);
        self::assertIsString($actor);
        if (!is_int($stepCount) && !(is_string($stepCount) && ctype_digit($stepCount))) {
            self::fail('接管模板缺少有效 step_count');
        }
        $journal = new MigrationJournal($this->conn());
        $journal->bootstrap();
        $attempt = MigrationAttempt::prepared(
            $batchId,
            'host',
            '0001',
            'up',
            'adopt_baseline',
            $filename,
            $checksum,
            $upChecksum,
            $targetHash,
            $manifestHash,
            $planHash,
            $recoveryRef,
            $actor,
            (int) $stepCount,
            self::dialect(),
        );
        $journal->insertPrepared($attempt);
        if ($shouldExecute) {
            $journal->markExecuting($attempt);
        }

        return $attempt->id;
    }

    private function runner(): MigrationRunner
    {
        return new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['host' => self::migrationsDir()]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
            null,
            $this->downPolicy(),
        );
    }

    private function downPolicy(): MigrationDownPolicy
    {
        $target = MigrationDownPolicy::probeTarget($this->conn(), self::dialect());
        $target['purpose'] = 'isolated_migration_test';

        return MigrationDownPolicy::forTargets([$target]);
    }

    /**
     * MySQL 迁移文件在迁移目录的 mysql/ 子目录（与 MigrationCommand 同一约定）。
     */
    private static function migrationsDir(): string
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return self::MIGRATIONS . '/mysql';
        }

        return self::MIGRATIONS;
    }

    /**
     * @return Params
     */
    private static function dbParams(string $dbname): array
    {
        $params = DatabaseUrlParser::parse(self::$url ?? '');
        $params['dbname'] = $dbname;

        return $params;
    }

    private static function dialect(): MigrationDialect
    {
        self::assertNotNull(self::$dialect);

        return self::$dialect;
    }

    private static function scratchName(): string
    {
        self::assertNotNull(self::$scratchDb);

        return self::$scratchDb;
    }

    private function conn(): Connection
    {
        self::assertNotNull($this->conn);

        return $this->conn;
    }

    private function resetSchema(): void
    {
        $this->terminateOtherSessions();
        if (self::dialect() === MigrationDialect::Mysql) {
            // 已获授权的独立空库只清理本夹具数据库内对象，不 CREATE/DROP DATABASE。
            $tables = $this->conn()->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $this->conn()->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }
            $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

            return;
        }
        $this->conn()->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn()->executeStatement('CREATE SCHEMA public');
    }

    /**
     * 共享隔离库在每个用例开始前必须真的没有其他会话；刚关闭的 PHP/PDO 会话在数据库侧
     * 退净有异步窗口，不能让它被 0008/0009 down 的真实消费者门禁误判成外部占用。
     */
    private function terminateOtherSessions(): void
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            $ids = $this->conn()->fetchFirstColumn(
                'SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()',
            );
            foreach ($ids as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    self::fail('MySQL 会话标识返回了非整数值');
                }
                $this->conn()->executeStatement('KILL ' . (int) $id);
            }
        } else {
            $this->conn()->executeStatement(
                'SELECT pg_terminate_backend(pid) FROM pg_stat_activity'
                . ' WHERE pid <> pg_backend_pid() AND datname = current_database()',
            );
        }

        $sql = self::dialect() === MigrationDialect::Mysql
            ? 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()'
            : 'SELECT COUNT(*) FROM pg_stat_activity WHERE pid <> pg_backend_pid() AND datname = current_database()'
                . " AND backend_type IS DISTINCT FROM 'autovacuum worker'";
        for ($attempt = 0; $attempt < 20; $attempt++) {
            if ($this->countRows($sql) === 0) {
                return;
            }
            usleep(50000);
        }
        self::fail('隔离迁移测试库仍有未退净的其他数据库会话');
    }

    private function installLegacyBaseline(): void
    {
        $catalog = MigrationCatalog::load(['host' => self::migrationsDir()]);
        $baseline = $catalog->forNamespace('host')[0];
        $native = $this->conn()->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);
        $native->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        if (self::dialect() === MigrationDialect::Postgres) {
            $native->exec($baseline->sql());

            return;
        }
        foreach (\Sandadmin\Infra\Migration\SqlStatementSplitter::split($baseline->sql()) as $statement) {
            $native->exec($statement);
        }
    }

    private function tableExists(string $table): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return $this->countRows(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            ) === 1;
        }

        return is_string($this->conn()->fetchOne('SELECT to_regclass(:t)', ['t' => $table]));
    }

    private function columnExists(string $table, string $column): bool
    {
        [$sql, $params] = $this->columnQuery('COUNT(*)', $table, $column);

        return $this->countRows($sql, $params) === 1;
    }

    private function varcharLength(string $table, string $column): string
    {
        [$sql, $params] = $this->columnQuery('character_maximum_length', $table, $column);
        $length = $this->conn()->fetchOne($sql, $params);
        if (!is_int($length) && !is_string($length)) {
            self::fail("{$table}.{$column} 的长度定义读不出来");
        }

        return (string) $length;
    }

    /**
     * information_schema.columns 的当前库条件两边写法不同：
     * PG 有 schema 概念，绑定 public；MySQL 的 schema 即库，用 DATABASE() 表达式。
     *
     * @return array{string, array<string, string>}
     */
    private function columnQuery(string $select, string $table, string $column): array
    {
        $params = ['table' => $table, 'column' => $column];
        if (self::dialect() === MigrationDialect::Mysql) {
            $schema = 'DATABASE()';
        } else {
            $schema = ':schema';
            $params['schema'] = 'public';
        }

        return [
            "SELECT {$select} FROM information_schema.columns"
            . " WHERE table_schema = {$schema} AND table_name = :table AND column_name = :column",
            $params,
        ];
    }

    /** @param array<string, mixed> $params */
    private function countRows(string $sql, array $params = []): int
    {
        $value = $this->conn()->fetchOne($sql, $params);
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            self::fail('COUNT 查询返回了非整数值');
        }

        return (int) $value;
    }

    /** @return list<string> 跳过 D01 退役区间后的全部活跃宿主迁移版本 */
    private static function activeHostVersions(): array
    {
        $versions = [];
        foreach (MigrationCatalog::load(['host' => self::migrationsDir()])->forNamespace('host') as $file) {
            if (!MigrationRetirement::isRetired($file)) {
                $versions[] = $file->version;
            }
        }

        return $versions;
    }

    /** @return list<string> 退役区间之后的活跃宿主迁移版本 */
    private static function postRetirementHostVersions(): array
    {
        return array_values(array_filter(
            self::activeHostVersions(),
            static fn (string $version): bool => $version > '0040',
        ));
    }

    private static function latestHostVersion(): string
    {
        $versions = self::activeHostVersions();
        self::assertNotEmpty($versions);

        return $versions[count($versions) - 1];
    }

    /** @return list<string> 活跃迁移从最新递减到 $floor（含） */
    private static function activeVersionsDownTo(string $floor): array
    {
        return array_reverse(array_values(array_filter(
            self::activeHostVersions(),
            static fn (string $version): bool => $version >= $floor,
        )));
    }

    /** @return list<string> */
    private static function versionsUp(int $from, int $to): array
    {
        return array_reverse(self::versionsDown($to, $from));
    }

    /** @return list<string> 从 $from 递减到 $to 的四位迁移版本号 */
    private static function versionsDown(int $from, int $to): array
    {
        return array_map(static fn (int $version): string => sprintf('%04d', $version), range($from, $to, -1));
    }
}
