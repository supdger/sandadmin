<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginState;
use Sandadmin\Module\Package\SessionLifecycleAuthorization;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 正式 tools/package-ops 进程在已初始化宿主库上的行为：多插件共库迁移、迁移中断恢复与网页申请复核。
 * 需要 SAND_TEST_DB_URL 指向已应用宿主迁移的 PostgreSQL 或 MySQL；宿主文件一律用临时副本。
 */
final class PackageHostDatabaseTest extends TestCase
{
    private const APPS = ['sand-alpha', 'sand-beta', 'flow'];

    private const TABLES = ['sand_alpha_items', 'sand_alpha_extra', 'sand_beta_items'];

    private string $url = '';

    private string $dir = '';

    private string $repo = '';

    private Connection $conn;

    private MigrationDialect $dialect;

    /** @var list<string> 本用例已成功创建的 scratch 库 */
    private array $scratchDatabases = [];

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已应用宿主迁移的 PostgreSQL 或 MySQL');
        }
        $this->url = $url;
        $this->conn = $this->connect();
        $this->dialect = MigrationDialect::fromConnection($this->conn);
        $this->wipe();
        $this->dir = FileKit::scratchRoot();
        $this->repo = $this->dir . '/repo';
        foreach (['contract', 'server/plugin/sandadmin/config', 'server/plugin/sandadmin/contract',
            'server/plugin/sandadmin/resource', 'server/plugin/sandadmin/src/Contract'] as $tree) {
            self::copyTree(PackageKit::repoRoot() . '/' . $tree, $this->repo . '/' . $tree);
        }
        self::assertTrue(copy(PackageKit::repoRoot() . '/server/build-manifest.json', $this->repo . '/server/build-manifest.json'));
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            try {
                $this->dropScratchDatabases();
                $this->wipe();
            } finally {
                $this->conn->close();
            }
        }
        if ($this->dir !== '') {
            FileKit::removeTree($this->dir);
        }
    }

    public function testInstallAndUpgradeShareTheHostLedgerWithOtherPlugins(): void
    {
        $hostRows = $this->ledgerRows('host');
        self::assertNotSame([], $hostRows, '测试库必须已有宿主账本');

        $this->ops('install', $this->package('sand-alpha', '1.0.0', 1));
        self::assertFalse($this->registry()->isExecutable('sand-alpha'), '新装未启用不得执行');
        $this->ops('enable', 'sand-alpha');
        self::assertTrue($this->registry()->isExecutable('sand-alpha'));
        $this->ops('install', $this->package('sand-beta', '1.0.0', 1));
        $this->ops('upgrade', $this->package('sand-alpha', '1.1.0', 2));

        self::assertSame(['0001', '0002'], $this->ledgerRows('sand-alpha'));
        self::assertSame(['0001'], $this->ledgerRows('sand-beta'));
        self::assertSame($hostRows, $this->ledgerRows('host'), '插件迁移不得改动宿主账本');
        $objects = MigrationSchema::probeObjects($this->conn, $this->dialect);
        self::assertSame(self::TABLES, $this->existingTables());
        $this->assertAppliedStructure('sand-alpha', '0002', $objects);
        $this->assertAppliedStructure('sand-beta', '0001', $objects);
        self::assertTrue($this->registry()->isExecutable('sand-alpha'), '升级恢复原启用态');

        // 装过插件后，宿主自己的迁移器仍能核对通过
        $dir = PackageKit::repoRoot() . '/server/plugin/sandadmin/database/migrations' . ($this->isMysql() ? '/mysql' : '');
        $host = $this->connect();
        try {
            $report = (new MigrationRunner($host, MigrationCatalog::load(['host' => $dir]), new ManualRecoveryPoint('integration-test'), 'phpunit'))->upgrade();
        } finally {
            $host->close();
        }
        self::assertSame([], $report['executed']);

        $this->ops('disable', 'sand-alpha');
        self::assertFalse($this->registry()->isExecutable('sand-alpha'));
    }

    public function testPluginCannotRecordUnderAnotherNamespace(): void
    {
        $output = $this->ops('install', $this->package('sand-alpha', '1.0.0', 1, 'host'), 1);

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertSame([], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** 越权 DDL 必须在首条迁移 SQL 前拒绝：宿主结构、数据、迁移账本与意图都保持原样。 */
    public function testMigrationTouchingHostObjectIsRejectedBeforeAnySql(): void
    {
        $hostRows = $this->ledgerRows('host');
        $usersBefore = $this->tableRows('sand_system_user');
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));

        $output = $this->ops(
            'install',
            $this->package('sand-alpha', '1.0.0', 1, null, 'ALTER TABLE sand_system_user DROP COLUMN phone;'),
            1,
        );

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('sand_system_user', $output);
        self::assertSame($usersBefore, $this->tableRows('sand_system_user'));
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame([], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** @return iterable<string, array{string}> */
    public static function postgresLineEndings(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
        yield 'CR' => ["\r"];
    }

    /** PostgreSQL 行注释边界与执行器一致时，藏在注释后的越权 DDL 必须在首条 SQL 前拒绝。 */
    #[DataProvider('postgresLineEndings')]
    #[Group('pgsql')]
    public function testPostgresLineEndingCannotHideHostDdl(string $lineEnding): void
    {
        $hostRows = $this->ledgerRows('host');
        $usersBefore = $this->tableRows('sand_system_user');
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        $hidden = '-- cover' . $lineEnding
            . 'ALTER TABLE sand_system_user DROP COLUMN phone;' . $lineEnding
            . 'ALTER TABLE sand_alpha_items ADD COLUMN note INT;' . $lineEnding
            . 'ALTER TABLE sand_alpha_items DROP COLUMN note;';

        $output = $this->ops(
            'install',
            $this->package('sand-alpha', '1.0.0', 1, null, $hidden),
            1,
        );

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('sand_system_user', $output);
        self::assertSame($usersBefore, $this->tableRows('sand_system_user'));
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame([], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** MySQL 可执行注释不得绕过对象所有权校验；PostgreSQL 中同一段字节只是普通注释。 */
    public function testMysqlExecutableCommentIsRejectedBeforeAnySql(): void
    {
        $hostRows = $this->ledgerRows('host');
        $usersBefore = $this->tableRows('sand_system_user');
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        $extraSql = $this->isMysql()
            ? "/* ordinary comment */\nALTER TABLE sand_alpha_items /*! RENAME TO sand_beta_items */;"
            : "/* ordinary comment */\n/*! SELECT 1 */;";
        $package = $this->package('sand-alpha', '1.0.0', 1, null, $extraSql);
        if (!$this->isMysql()) {
            $this->ops('install', $package);
            self::assertSame(['0001'], $this->ledgerRows('sand-alpha'));
            self::assertSame(['sand_alpha_items'], $this->existingTables());
            self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));

            return;
        }

        $output = $this->ops('install', $package, 1);

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('MySQL executable comment', $output);
        self::assertSame($usersBefore, $this->tableRows('sand_system_user'));
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame([], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** 宿主对象之外，其他插件前缀同样不得删改；合法插件迁移仍可完成并保留数据。 */
    public function testMigrationTouchingOtherPluginObjectIsRejectedBeforeAnySql(): void
    {
        $this->ops('install', $this->package('sand-beta', '1.0.0', 1));
        $this->conn->executeStatement('INSERT INTO sand_beta_items (id) VALUES (1)');
        $betaRows = $this->tableRows('sand_beta_items');
        $hostRows = $this->ledgerRows('host');

        $output = $this->ops(
            'install',
            $this->package('sand-alpha', '1.0.0', 1, null, 'DROP TABLE sand_beta_items;'),
            1,
        );

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('sand_beta_items', $output);
        self::assertSame($betaRows, $this->tableRows('sand_beta_items'));
        self::assertSame(['0001'], $this->ledgerRows('sand-beta'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame(['sand_beta_items'], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** 迁移词法必须跟随目标方言：PostgreSQL 反斜杠不吞边界，MySQL 转义字符串不误切。 */
    public function testMigrationLexerUsesTargetDialectBeforeAnyWrite(): void
    {
        if ($this->isMysql()) {
            $hostRows = $this->ledgerRows('host');
            $escaped = "ALTER TABLE sand_alpha_items ADD COLUMN escaped_note varchar(16) DEFAULT 'a"
                . chr(92) . chr(39) . ";b';\n"
                . 'ALTER TABLE sand_alpha_items DROP COLUMN escaped_note;';

            $this->ops('install', $this->package('sand-alpha', '1.0.0', 1, null, $escaped));

            self::assertSame(['0001'], $this->ledgerRows('sand-alpha'));
            self::assertSame(['sand_alpha_items'], $this->existingTables());
            self::assertFalse($this->tableColumnExists('sand_alpha_items', 'escaped_note'));
            self::assertSame($hostRows, $this->ledgerRows('host'));

            return;
        }
        $this->ops('install', $this->package('sand-beta', '1.0.0', 1));
        $this->conn->executeStatement('INSERT INTO sand_beta_items (id) VALUES (1)');
        $betaRows = $this->tableRows('sand_beta_items');
        $hostRows = $this->ledgerRows('host');
        $usersBefore = $this->tableRows('sand_system_user');
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        $hidden = "CREATE TABLE sand_alpha_hidden (\n"
            . "    id INT NOT NULL PRIMARY KEY,\n"
            . "    note varchar(8) DEFAULT '" . chr(92) . "'\n"
            . ");\n"
            . "ALTER TABLE sand_system_user DROP COLUMN phone;\n"
            . 'DROP TABLE sand_beta_items;';

        $output = $this->ops(
            'install',
            $this->package('sand-alpha', '1.0.0', 1, null, $hidden),
            1,
        );

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('statement 3', $output);
        self::assertStringContainsString('sand_system_user', $output);
        self::assertStringContainsString('sand_beta_items', $output);
        self::assertTrue($this->tableColumnExists('sand_system_user', 'phone'));
        self::assertSame($usersBefore, $this->tableRows('sand_system_user'));
        self::assertSame($betaRows, $this->tableRows('sand_beta_items'));
        self::assertSame(['0001'], $this->ledgerRows('sand-beta'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame(['sand_beta_items'], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /** 所有权变更属于禁止操作；即使目标是本插件表，也在执行前拒绝。 */
    public function testMigrationOwnershipOperationIsRejectedBeforeAnySql(): void
    {
        $output = $this->ops(
            'install',
            $this->package('sand-alpha', '1.0.0', 1, null, 'ALTER TABLE sand_alpha_items OWNER TO root;'),
            1,
        );

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, $output);
        self::assertStringContainsString('OWNER', $output);
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame([], $this->existingTables());
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
    }

    /**
     * 建表已执行、账本还没写时杀掉执行器。
     * MySQL 的建表已经隐式提交，恢复补记账但保留现场并报失败；PostgreSQL 随事务回滚，核实后可以干净收口。
     */
    public function testKilledBetweenDdlAndLedgerIsNeverReportedAsCleanRollback(): void
    {
        $this->killBeforeLedger('install', $this->package('sand-alpha', '1.0.0', 1));
        self::assertSame([], $this->ledgerRows('sand-alpha'));

        $plugin = $this->repo . '/server/plugin/sand-alpha';
        $journals = $this->repo . '/server/runtime/package-ops/install-*.json';
        $requestSql = "SELECT state, recovery_required FROM sand_system_lifecycle_request WHERE target_code = 'sand-alpha' ORDER BY id LIMIT 1";
        if (!$this->isMysql()) {
            $this->ops('recover', null);
            self::assertSame([], $this->existingTables());
            self::assertSame('aborted', $this->attemptState('sand-alpha'));
            self::assertDirectoryDoesNotExist($plugin);
            self::assertSame([], glob($journals));
            self::assertSame('failed', $this->conn->fetchOne($requestSql), '已回滚的申请必须结案');
            $this->ops('install', $this->package('sand-alpha', '1.0.0', 1));

            return;
        }
        self::assertSame(['sand_alpha_items'], $this->existingTables(), 'MySQL 建表已先于账本提交');
        // 重复恢复也不得变成成功
        for ($round = 0; $round < 2; $round++) {
            $output = $this->ops('recover', null, 1);
            self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $output);
            self::assertFileExists($plugin . '/manifest.json');
            self::assertCount(1, (array) glob($journals));
            self::assertSame(['sand_alpha_items'], $this->existingTables());
            self::assertSame('succeeded', $this->attemptState('sand-alpha'), '结构已到终态的意图应补记账结案');
            self::assertSame(['0001'], $this->ledgerRows('sand-alpha'));
            self::assertSame(PluginState::Broken, $this->registry()->pluginRecord('sand-alpha')?->state);
        }
        $this->ops('install', $this->package('sand-beta', '1.0.0', 1));
        self::assertSame(['0001'], $this->ledgerRows('sand-beta'), '意图结案后不得再挡住其他插件');
        $request = $this->conn->fetchAssociative($requestSql);
        self::assertIsArray($request);
        self::assertSame('recovering', $request['state']);
        self::assertContains($request['recovery_required'], [true, 1, '1', 't']);
    }

    /** 历史版本不算本次提交：PostgreSQL 升级随事务回滚后，旧文件与账本必须能恢复。 */
    public function testKilledUpgradeRestoresPreviousVersion(): void
    {
        $this->ops('install', $this->package('sand-alpha', '1.0.0', 1));
        $this->killBeforeLedger('upgrade', $this->package('sand-alpha', '1.1.0', 2));

        $this->ops('recover', null, $this->isMysql() ? 1 : 0);

        $manifest = (string) file_get_contents($this->repo . '/server/plugin/sand-alpha/manifest.json');
        if ($this->isMysql()) {
            self::assertStringContainsString('1.1.0', $manifest, 'MySQL 结构已前进，不得恢复旧文件');

            return;
        }
        self::assertStringContainsString('1.0.0', $manifest);
        self::assertSame(['0001'], $this->ledgerRows('sand-alpha'));
        self::assertSame('1.0.0', $this->registry()->installedVersion('sand-alpha'));
    }

    private function killBeforeLedger(string $operation, string $package): void
    {
        $blocker = $this->connect();
        // 只拦账本写入：读取放行，迁移会恰好停在建表之后、记账之前
        if ($this->isMysql()) {
            $blocker->executeStatement('LOCK TABLES sand_system_schema_migration READ');
        } else {
            $blocker->beginTransaction();
            $blocker->executeStatement('LOCK TABLE sand_system_schema_migration IN SHARE MODE');
        }
        try {
            $sessions = $this->otherSessions();
            $process = $this->start($operation, $package, $pipes);
            $reached = $this->waitFor(fn (): bool => $this->isMysql()
                ? $this->conn->fetchOne("SELECT COUNT(*) FROM sand_system_migration_attempt WHERE namespace = 'sand-alpha' AND state = 'sql_done'") > 0
                : $this->conn->fetchOne('SELECT COUNT(*) FROM pg_locks WHERE NOT granted AND relation = \'sand_system_schema_migration\'::regclass') > 0);
            self::assertTrue($reached, '执行器没有停在记账之前');
            proc_terminate($process, SIGKILL);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        } finally {
            if ($this->isMysql()) {
                $blocker->executeStatement('UNLOCK TABLES');
            } else {
                $blocker->rollBack();
            }
            $blocker->close();
        }
        self::assertTrue($this->waitFor(fn (): bool => array_diff($this->otherSessions(), $sessions) === []), '被杀执行器的数据库会话未退出');
        $this->expireLease();
    }

    /** PostgreSQL 单份迁移失败会整体回滚；遗留意图必须一并结案，不能挡住其他插件。 */
    public function testRolledBackPostgresFailureDoesNotBlockLaterPlugins(): void
    {
        if ($this->isMysql()) {
            $output = $this->ops('install', $this->package('sand-alpha', '1.0.0', 1, null, 'ALTER TABLE sand_alpha_missing ADD COLUMN note INT;'), 1);
            self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $output);
            self::assertFileExists($this->repo . '/server/plugin/sand-alpha/manifest.json');

            return;
        }
        $this->ops('install', $this->package('sand-alpha', '1.0.0', 1, null, 'ALTER TABLE sand_alpha_missing ADD COLUMN note INT;'), 1);
        self::assertSame([], $this->existingTables());
        self::assertSame('aborted', $this->attemptState('sand-alpha'));
        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');

        $this->ops('install', $this->package('sand-beta', '1.0.0', 1));
        self::assertSame(['0001'], $this->ledgerRows('sand-beta'));
    }

    /** @return iterable<string, array{string}> */
    public static function withdrawals(): iterable
    {
        yield '取消超级管理员' => ['UPDATE sand_system_user SET is_super = FALSE WHERE id = :user'];
        yield '停用账号' => ['UPDATE sand_system_user SET status = 2 WHERE id = :user'];
        yield '授权版本变更' => ['UPDATE sand_system_user SET authz_version = authz_version + 1 WHERE id = :user'];
        yield '会话被吊销' => ['UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP WHERE user_id = :user'];
        yield '会话已过期' => ["UPDATE sand_system_session SET create_time = '2020-01-01 00:00:00', expire_time = '2020-01-02 00:00:00' WHERE user_id = :user"];
        yield '会话空闲超时' => ["UPDATE sand_system_session SET last_active_time = '2020-01-01 00:00:00' WHERE user_id = :user"];
    }

    #[DataProvider('withdrawals')]
    public function testQueuedWebUninstallIsRefusedAfterAuthorizationIsWithdrawn(string $withdraw): void
    {
        [$userId, $publicId] = $this->queueWebUninstall();
        $plugin = $this->repo . '/server/plugin/flow';
        $files = $this->treeHash($plugin);
        $record = $this->registry()->pluginRecord('flow');
        self::assertGreaterThan(0, (int) $this->conn->executeStatement($withdraw, ['user' => $userId]));

        $this->ops('claim', null, 1, ['--request', $publicId]);

        self::assertSame($files, $this->treeHash($plugin));
        self::assertEquals($record, $this->registry()->pluginRecord('flow'));
        self::assertTrue($this->registry()->isExecutable('flow'));
        $request = $this->conn->fetchAssociative('SELECT state, stage, error_code FROM sand_system_lifecycle_request WHERE public_id = ?', [$publicId]);
        self::assertSame(['state' => 'failed', 'stage' => 'claim', 'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN], $request);
    }

    public function testQueuedWebUninstallRunsWhileAuthorizationStands(): void
    {
        [, $publicId] = $this->queueWebUninstall();

        $this->ops('claim', null, 0, ['--request', $publicId]);

        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/flow');
        self::assertSame(PluginState::Uninstalled, $this->registry()->pluginRecord('flow')?->state);
    }

    /** @return array{int, string} 申请人与申请号 */
    private function queueWebUninstall(): array
    {
        $zip = $this->dir . '/flow.zip';
        PackageKit::makeZip($zip, [
            'manifest.json' => $this->manifest('flow', '1.0.0'),
            'plugin/flow/README.md' => 'flow',
        ]);
        $this->ops('install', $zip);
        $this->ops('enable', 'flow');
        $userId = UserFixture::ensureUser($this->conn, '13900002009', '卸载申请人', '插件操作部');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = TRUE, status = 1 WHERE id = ?', [$userId]);
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);
        $authorization = (new SessionLifecycleAuthorization($this->conn))->snapshot($userId, (int) $this->conn->lastInsertId());
        self::assertNotNull($authorization);
        // 网页入口已关闭；旧版本留在队列里的网页申请被认领时仍须复核授权
        $task = (new DbalLifecycleQueue($this->conn, $userId))->enqueue(
            'plugin_uninstall',
            'flow',
            'official',
            'req-host-db',
            hash('sha256', 'req-host-db'),
            'user',
            'user:' . $userId,
            ['authorization' => $authorization],
            '1.0.0',
        );

        return [$userId, $task->publicId];
    }

    /**
     * @param list<string> $options
     */
    private function ops(string $command, ?string $operand, int $exitCode = 0, array $options = []): string
    {
        $process = $this->start($command, $operand, $pipes, $options);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame($exitCode, proc_close($process), $command . ' ' . $operand . "\n" . $output);

        return $output;
    }

    /**
     * @param array<int, resource>|null $pipes
     * @param list<string> $options
     * @param-out array<int, resource> $pipes
     * @return resource
     */
    private function start(string $command, ?string $operand, ?array &$pipes, array $options = [])
    {
        $args = [PHP_BINARY, PackageKit::repoRoot() . '/tools/package-ops', $command];
        if ($operand !== null) {
            $args[] = $operand;
        }
        array_push($args, '--repo-root', $this->repo, '--allow-unsigned', '--recovery-point', 'integration-test', ...$options);
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SAND_DB_URL' => $this->url] + getenv());
        self::assertIsResource($process);

        return $process;
    }

    /** @param \Closure(): bool $condition */
    private function waitFor(\Closure $condition): bool
    {
        for ($i = 0; $i < 200; $i++) {
            if ($condition()) {
                return true;
            }
            usleep(50_000);
        }

        return false;
    }

    /** 版本 1 建 items 表，版本 2 给它加列并建 extra 表；结构清单按真实库探测生成。 */
    private function package(string $app, string $version, int $migrations, ?string $namespace = null, string $extraSql = ''): string
    {
        $prefix = str_replace('-', '_', $app) . '_';
        $sql = array_slice([
            '0001_create_items' => ["CREATE TABLE {$prefix}items (id INT NOT NULL PRIMARY KEY);", "DROP TABLE {$prefix}items;"],
            '0002_add_note' => [
                "ALTER TABLE {$prefix}items ADD COLUMN note INT;\nCREATE TABLE {$prefix}extra (id INT NOT NULL PRIMARY KEY);",
                "DROP TABLE {$prefix}extra;\nALTER TABLE {$prefix}items DROP COLUMN note;",
            ],
        ], 0, $migrations);
        $db = $this->dir . '/package-' . $app . '-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($db, 0700));
        $header = "-- 迁移版本（release_version）：1.0.0\n";
        foreach ($sql as $name => [$up, $down]) {
            file_put_contents("{$db}/{$name}.sql", $header . $up . "\n" . $extraSql . "\n");
            file_put_contents("{$db}/{$name}.down.sql", $header . $down . "\n");
        }
        $files = MigrationCatalog::load([$app => $db])->forNamespace($app);
        file_put_contents($db . '/schema-contract.json', $this->schemaContract($namespace ?? $app, $files, $sql));

        $entries = [
            'manifest.json' => $this->manifest($app, $version, [
                'migrations' => ['namespace' => $namespace ?? $app, 'directories' => [
                    'pgsql' => 'database/migrations', 'mysql' => 'database/migrations',
                ]],
            ]),
        ];
        foreach (new \FilesystemIterator($db, \FilesystemIterator::SKIP_DOTS) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $entries["plugin/{$app}/database/migrations/" . $file->getFilename()] = (string) file_get_contents($file->getPathname());
        }
        $zip = $db . '.zip';
        PackageKit::makeZip($zip, $entries);

        return $zip;
    }

    /** @param array<string, mixed> $extra */
    private function manifest(string $app, string $version, array $extra = []): string
    {
        return (string) json_encode([
            'app' => $app,
            'version' => $version,
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['pgsql', 'mysql'],
        ] + $extra);
    }

    /**
     * @param list<\Sandadmin\Infra\Migration\MigrationFile> $files
     * @param array<string, array{string, string}> $sql
     */
    private function schemaContract(string $namespace, array $files, array $sql): string
    {
        // 探测用同名表：在独立库里做，避免碰到已装插件的真实表
        $scratchName = $this->createScratchDatabase();
        $scratch = null;
        try {
            $scratch = $this->connect($scratchName);
            $before = MigrationSchema::probeObjects($scratch, $this->dialect);
            $versions = ['0000' => ['complete' => true, 'evidence' => 'phpunit', 'objects' => []]];
            $down = [];
            $steps = [];
            $managed = [];
            foreach ($files as $i => $file) {
                foreach (array_filter(array_map('trim', explode(';', array_values($sql)[$i][0]))) as $statement) {
                    $scratch->executeStatement($statement);
                }
                $objects = array_diff_key(MigrationSchema::probeObjects($scratch, $this->dialect), $before);
                $managed += $objects;
                $versions[$file->version] = ['complete' => true, 'evidence' => 'phpunit', 'objects' => $objects];
                $down[$file->version] = sprintf('%04d', (int) $file->version - 1);
                $steps[$file->version] = [
                    'up' => ['name' => $file->name, 'sha256' => $file->checksum, 'steps' => MigrationSchema::stepsForSql($file->sql(), $file->version, 'up', $this->dialect)],
                    'down' => ['name' => $file->downName, 'sha256' => $file->downChecksum(), 'steps' => MigrationSchema::stepsForSql($file->downSql(), $file->version, 'down', $this->dialect)],
                ];
            }
        } finally {
            if ($scratch instanceof Connection) {
                $scratch->close();
            }
            $this->dropScratchDatabase($scratchName);
        }

        return MigrationSchema::encodeCanonical([
            'format_version' => 1,
            'dialect' => $this->dialect->value,
            'namespaces' => [$namespace => [
                'versions' => $versions,
                'managed_objects' => array_keys($managed),
                'down_terminal' => $down,
                'files' => $steps,
            ]],
        ]);
    }

    /** @param array<string, mixed> $objects */
    private function assertAppliedStructure(string $app, string $version, array $objects): void
    {
        $schema = MigrationSchema::fromFile($this->repo . "/server/plugin/{$app}/database/migrations/schema-contract.json", $this->dialect);
        self::assertSame([], MigrationSchema::diff(
            $schema->expectedObjects($app, $version),
            MigrationSchema::filterManagedObjects($objects, $schema->managedObjectKeys($app)),
        ));
    }

    /** @return list<string> */
    private function ledgerRows(string $namespace): array
    {
        $versions = [];
        foreach ($this->conn->fetchFirstColumn(
            "SELECT version FROM sand_system_schema_migration WHERE namespace = ? AND status = 'applied' ORDER BY version",
            [$namespace],
        ) as $version) {
            self::assertIsString($version);
            $versions[] = $version;
        }

        return $versions;
    }

    private function attemptState(string $namespace): ?string
    {
        $state = $this->conn->fetchOne('SELECT state FROM sand_system_migration_attempt WHERE namespace = ? ORDER BY create_time DESC LIMIT 1', [$namespace]);

        return is_string($state) ? $state : null;
    }

    private function tableRows(string $table): int
    {
        self::assertMatchesRegularExpression('/\A[a-z0-9_]+\z/', $table);
        $rows = $this->conn->fetchOne('SELECT COUNT(*) FROM ' . $table);
        self::assertTrue(is_int($rows) || (is_string($rows) && ctype_digit($rows)));

        return (int) $rows;
    }

    private function tableColumnExists(string $table, string $column): bool
    {
        return array_key_exists($column, $this->conn->createSchemaManager()->listTableColumns($table));
    }

    private function attemptRows(string $namespace): int
    {
        $rows = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_migration_attempt WHERE namespace = ?', [$namespace]);
        self::assertTrue(is_int($rows) || (is_string($rows) && ctype_digit($rows)));

        return (int) $rows;
    }

    /** @return list<string> */
    private function existingTables(): array
    {
        $existing = $this->conn->createSchemaManager()->listTableNames();

        return array_values(array_filter(self::TABLES, static fn (string $table): bool => array_intersect([$table, 'public.' . $table], $existing) !== []));
    }

    /**
     * 本库其他会话；同一进程里别的用例可能一直握着连接，只能按启动执行器前后的差集判断它是否退出。
     *
     * @return list<string>
     */
    private function otherSessions(): array
    {
        $ids = $this->conn->fetchFirstColumn($this->isMysql()
            ? 'SELECT CAST(ID AS CHAR) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = DATABASE()'
            : 'SELECT CAST(pid AS TEXT) FROM pg_stat_activity WHERE pid <> pg_backend_pid() AND datname = current_database() AND backend_type = \'client backend\'');

        return array_values(array_filter($ids, is_string(...)));
    }

    /** 等价于租约自然到期：被杀进程没有机会释放。 */
    private function expireLease(): void
    {
        $this->conn->executeStatement(
            "UPDATE sand_system_lock SET owner_id = NULL, lease_token = NULL, expire_time = NULL WHERE lock_key = 'host.plugin.lifecycle'",
        );
    }

    private function treeHash(string $root): string
    {
        $hashes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $hashes[$file->getPathname()] = hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);

        return (string) json_encode($hashes);
    }

    private function registry(): DbalPluginRegistry
    {
        return new DbalPluginRegistry($this->conn);
    }

    private function isMysql(): bool
    {
        return $this->dialect === MigrationDialect::Mysql;
    }

    private function connect(?string $database = null): Connection
    {
        $params = DatabaseUrlParser::parse($this->url);
        if ($database !== null) {
            $params['dbname'] = $database;
        }

        return DriverManager::getConnection($params);
    }

    /** 对象键带库内 schema 名：PostgreSQL 恒为 public；MySQL 以 DATABASE() 归一，与库名无关。 */
    private function createScratchDatabase(): string
    {
        $database = 'sand_package_scratch_' . bin2hex(random_bytes(8));
        self::assertFalse($this->databaseExists($database), 'scratch 库名冲突：' . $database);
        $this->conn->executeStatement('CREATE DATABASE ' . $database);
        $this->scratchDatabases[] = $database;

        return $database;
    }

    private function databaseExists(string $database): bool
    {
        $rows = $this->conn->fetchOne($this->isMysql()
            ? 'SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?'
            : 'SELECT COUNT(*) FROM pg_database WHERE datname = ?', [$database]);
        self::assertTrue(is_int($rows) || (is_string($rows) && ctype_digit($rows)));

        return (int) $rows > 0;
    }

    private function dropScratchDatabase(string $database): void
    {
        if (!in_array($database, $this->scratchDatabases, true)) {
            throw new \LogicException('只能删除本用例创建的 scratch 库');
        }
        $this->conn->executeStatement('DROP DATABASE ' . $database);
        $this->scratchDatabases = array_values(array_filter(
            $this->scratchDatabases,
            static fn (string $scratch): bool => $scratch !== $database,
        ));
    }

    private function dropScratchDatabases(): void
    {
        foreach ($this->scratchDatabases as $database) {
            $this->dropScratchDatabase($database);
        }
    }

    private function wipe(): void
    {
        foreach (self::TABLES as $table) {
            $this->conn->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        $this->conn->executeStatement('DELETE FROM sand_system_lifecycle_request');
        foreach (self::APPS as $app) {
            $this->conn->executeStatement('DELETE FROM sand_system_schema_migration WHERE namespace = ?', [$app]);
            $this->conn->executeStatement('DELETE FROM sand_system_migration_attempt WHERE namespace = ?', [$app]);
            $this->conn->executeStatement('DELETE FROM sand_system_plugin_object WHERE plugin_code = ?', [$app]);
            $this->conn->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);
        }
        $this->conn->executeStatement("DELETE FROM sand_system_session WHERE user_id IN (SELECT id FROM sand_system_user WHERE phone = '13900002009')");
        $this->expireLease();
    }

    private static function copyTree(string $from, string $to): void
    {
        self::assertTrue(is_dir($to) || mkdir($to, 0755, true));
        foreach (new \FilesystemIterator($from, \FilesystemIterator::SKIP_DOTS) as $item) {
            self::assertInstanceOf(\SplFileInfo::class, $item);
            $target = $to . '/' . $item->getFilename();
            if ($item->isDir()) {
                self::copyTree($item->getPathname(), $target);
            } else {
                self::assertTrue(copy($item->getPathname(), $target));
            }
        }
    }
}
