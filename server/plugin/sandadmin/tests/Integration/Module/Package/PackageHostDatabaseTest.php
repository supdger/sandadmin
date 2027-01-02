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
use Sandadmin\Infra\Migration\MigrationAttempt;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\OwnershipRecord;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PluginNamingGuard;
use Sandadmin\Module\Package\PluginState;
use Sandadmin\Module\Package\SessionLifecycleAuthorization;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\RestrictedMysqlAccount;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 正式 tools/package-ops 进程在已初始化宿主库上的行为：带迁移的包一律拒绝、卸载保数据、恢复只读与网页申请复核。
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
                $this->wipe();
            } finally {
                $this->conn->close();
            }
        }
        if ($this->dir !== '') {
            FileKit::removeTree($this->dir);
        }
    }

    public function testPlainPluginsLeaveHostLedgerUntouched(): void
    {
        $hostRows = $this->ledgerRows('host');
        self::assertNotSame([], $hostRows, '测试库必须已有宿主账本');

        $this->ops('install', $this->plainPackage('sand-alpha', '1.0.0'));
        self::assertFalse($this->registry()->isExecutable('sand-alpha'), '新装未启用不得执行');
        $this->ops('enable', 'sand-alpha');
        $this->ops('install', $this->plainPackage('sand-beta', '1.0.0'));
        $this->ops('upgrade', $this->plainPackage('sand-alpha', '1.1.0'));

        self::assertSame('1.1.0', $this->registry()->installedVersion('sand-alpha'));
        self::assertTrue($this->registry()->isExecutable('sand-alpha'), '升级恢复原启用态');
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));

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

    /** @return iterable<string, array{string, string}> 迁移 SQL 与应得错误码 */
    public static function migrationSql(): iterable
    {
        yield '只建自己的表' => ['CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY);', ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN];
        yield '删宿主表的列' => ['ALTER TABLE sand_system_user DROP COLUMN phone;', ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION];
        yield '用 TABLE 查询拷宿主数据' => ['CREATE TABLE sand_alpha_items TABLE sand_system_user;', ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION];
    }

    /** 安装和升级都在任何改动之前拒绝：文件、插件登记、迁移账本、申请单与表结构保持原样。 */
    #[DataProvider('migrationSql')]
    public function testMigrationPackageIsRefusedFirst(string $sql, string $code): void
    {
        $hostRows = $this->ledgerRows('host');
        $users = $this->tableRows('sand_system_user');
        $plugin = $this->repo . '/server/plugin/sand-alpha';

        self::assertStringContainsString(
            $code,
            $this->ops('install', $this->migrationPackage('sand-alpha', '1.0.0', $sql), 1),
        );
        self::assertDirectoryDoesNotExist($plugin);
        self::assertNull($this->registry()->pluginRecord('sand-alpha'));
        self::assertSame(0, $this->tableRows('sand_system_lifecycle_request'));

        $this->ops('install', $this->plainPackage('sand-alpha', '1.0.0'));
        $files = $this->treeHash($plugin);
        $record = $this->registry()->pluginRecord('sand-alpha');
        self::assertStringContainsString(
            $code,
            $this->ops('upgrade', $this->migrationPackage('sand-alpha', '1.1.0', $sql), 1),
        );

        self::assertSame($files, $this->treeHash($plugin));
        self::assertEquals($record, $this->registry()->pluginRecord('sand-alpha'));
        self::assertSame($hostRows, $this->ledgerRows('host'));
        self::assertSame([], $this->ledgerRows('sand-alpha'));
        self::assertSame(0, $this->attemptRows('sand-alpha'));
        self::assertSame([], $this->existingTables());
        self::assertSame($users, $this->tableRows('sand_system_user'));
        self::assertArrayHasKey('phone', $this->conn->createSchemaManager()->listTableColumns('sand_system_user'));
    }

    /** 早先版本装过、已经建了表的插件：卸载只移走文件，表、数据、迁移账本与对象登记都要留下。 */
    public function testUninstallKeepsPluginTables(): void
    {
        $this->ops('install', $this->plainPackage('sand-alpha', '1.0.0'));
        $this->seedMigratedTable('sand-alpha');

        $this->ops('uninstall', 'sand-alpha');

        self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/sand-alpha');
        self::assertSame(PluginState::Uninstalled, $this->registry()->pluginRecord('sand-alpha')?->state);
        self::assertSame(1, $this->tableRows('sand_alpha_items'));
        self::assertSame(['0001'], $this->ledgerRows('sand-alpha'));
        $owned = $this->registry()->ownedObjects('sand-alpha');
        self::assertSame(['sand_alpha_items'], array_column($owned, 'objectName'));
        self::assertSame([OwnershipRecord::STATE_RETAINED], array_column($owned, 'ownershipState'));
    }

    /** @return iterable<string, array{bool}> */
    public static function interruptedMigrations(): iterable
    {
        yield '意图未结案' => [true];
        yield '已经记账' => [false];
    }

    /** 迁移中途断掉的旧现场：恢复不执行也不补记迁移，保留文件、表与日志等人工核查。 */
    #[DataProvider('interruptedMigrations')]
    public function testRecoverNeverTouchesInterruptedMigration(bool $isOpen): void
    {
        $plugin = $this->repo . '/server/plugin/sand-alpha';
        self::assertTrue(mkdir($plugin . '/database/migrations', 0755, true));
        file_put_contents($plugin . '/manifest.json', $this->manifest('sand-alpha', '1.0.0', self::migrationSpec('sand-alpha')));
        file_put_contents($plugin . '/database/migrations/0001_create_items.sql', 'DROP TABLE sand_alpha_items;');
        $journal = new PackageJournal($this->repo . '/server/runtime/package-ops');
        $id = $journal->begin('install', 'sand-alpha', 'keep', $plugin);
        $journal->mark($id, 'placed');
        $journal->mark($id, 'migrating');
        if ($isOpen) {
            $this->conn->executeStatement('CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY)');
            (new MigrationJournal($this->conn))->insertPrepared($this->openAttempt('sand-alpha'));
        } else {
            $this->seedMigratedTable('sand-alpha');
        }
        $ledger = $this->ledgerRows('sand-alpha');
        $files = $this->treeHash($plugin);

        $output = $this->ops('recover', null, 1);

        self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED, $output);
        self::assertSame($files, $this->treeHash($plugin));
        self::assertSame([$id], $journal->pendingIds());
        self::assertSame(['sand_alpha_items'], $this->existingTables());
        self::assertSame($ledger, $this->ledgerRows('sand-alpha'));
        self::assertSame($isOpen ? MigrationAttempt::STATE_PREPARED : null, $this->attemptState('sand-alpha'));
    }

    private function openAttempt(string $app): MigrationAttempt
    {
        $hash = hash('sha256', 'phpunit');

        return MigrationAttempt::prepared(
            bin2hex(random_bytes(16)),
            $app,
            '0001',
            'up',
            'migrate',
            '0001_create_items.sql',
            $hash,
            $hash,
            $hash,
            $hash,
            $hash,
            'integration-test',
            'phpunit',
            1,
            $this->dialect,
        );
    }

    /** 造出 0001 已经执行过的状态：一张带一行数据的表、账本行与对象登记。 */
    private function seedMigratedTable(string $app): void
    {
        $this->conn->executeStatement('CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY)');
        $this->conn->insert('sand_alpha_items', ['id' => 1]);
        $this->conn->executeStatement($this->dialect->ledgerUpsertSql(), [
            'namespace' => $app,
            'version' => '0001',
            'filename' => '0001_create_items.sql',
            'checksum' => hash('sha256', 'phpunit'),
            'direction' => 'up',
            'status' => 'applied',
            'release_version' => '1.0.0',
            'applied_by' => 'phpunit',
            'execution_ms' => 1,
        ]);
        if ($this->registry()->pluginRecord($app) === null) {
            return;
        }
        $this->registry()->recordOwnership($app, [new OwnershipRecord(
            pluginCode: $app,
            connectionName: 'default',
            databaseIdentity: 'phpunit',
            schemaName: 'public',
            objectType: 'table',
            objectName: 'sand_alpha_items',
            migrationNamespace: $app,
            migrationVersion: '0001',
            definitionHash: hash('sha256', 'phpunit'),
        )]);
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

    /** 正式部署的业务账号只有本库权限：安装、认领排队申请和恢复中断申请都得跑通。 */
    #[Group('mysql')]
    public function testRestrictedAccountClaimsAndRecovers(): void
    {
        $account = RestrictedMysqlAccount::create($this->conn, $this->url);
        $this->url = $account->url;
        try {
            [, $publicId] = $this->queueWebUninstall();

            $this->ops('claim', null, 0, ['--request', $publicId]);
            self::assertDirectoryDoesNotExist($this->repo . '/server/plugin/flow');
            self::assertSame(PluginState::Uninstalled, $this->registry()->pluginRecord('flow')?->state);

            // 认领后、改动任何文件前进程就没了
            $this->conn->executeStatement(
                "UPDATE sand_system_lifecycle_request SET state = 'running', stage = NULL, recovery_ref = NULL WHERE public_id = ?",
                [$publicId],
            );
            $this->ops('recover', null);
            self::assertSame('failed', $this->conn->fetchOne('SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?', [$publicId]));
        } finally {
            $account->drop();
        }
    }

    /** leased 宿主的命令行没有发号许可：全部插件变更在写库和暂存安装包之前拒绝，切回 compat 后照常可用。 */
    public function testLeasedHostRefusesEveryPluginChange(): void
    {
        $this->ops('install', $this->plainPackage('flow', '1.0.0'));
        $this->ops('enable', 'flow');
        $plugins = $this->repo . '/server/plugin';
        $work = $this->repo . '/server/runtime/package-ops';
        $files = [$this->treeHash($plugins), $this->treeHash($work)];
        $record = $this->registry()->pluginRecord('flow');
        $requests = $this->tableRows('sand_system_lifecycle_request');
        $settings = $this->tableRows('sand_system_setting');
        $commands = [
            'install' => $this->plainPackage('sand-beta', '1.0.0'),
            'install-enable' => $this->plainPackage('sand-beta', '1.0.0'),
            'upgrade' => $this->plainPackage('flow', '1.1.0'),
            'enable' => 'flow',
            'disable' => 'flow',
            'uninstall' => 'flow',
        ];
        $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
        putenv('DB_LEGACY_SNOWFLAKE_MODE=leased');
        try {
            foreach ($commands as $command => $operand) {
                $output = $this->ops($command, $operand, 1);

                self::assertStringContainsString(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $output);
                self::assertStringContainsString('legacy-id-cutover.md', $output);
                self::assertSame($files, [$this->treeHash($plugins), $this->treeHash($work)], $command);
                self::assertEquals($record, $this->registry()->pluginRecord('flow'), $command);
                self::assertNull($this->registry()->pluginRecord('sand-beta'), $command);
                self::assertSame($requests, $this->tableRows('sand_system_lifecycle_request'), $command);
                self::assertSame($settings, $this->tableRows('sand_system_setting'), $command);
            }
        } finally {
            putenv($mode === false ? 'DB_LEGACY_SNOWFLAKE_MODE' : 'DB_LEGACY_SNOWFLAKE_MODE=' . $mode);
        }
        $this->ops('disable', 'flow');
        self::assertFalse($this->registry()->isExecutable('flow'));
    }

    /** @return array{int, string} 申请人与申请号 */
    private function queueWebUninstall(): array
    {
        $zip = $this->dir . '/flow.zip';
        PackageKit::releaseZip($zip, 'flow', ['version' => '1.0.0']);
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
        array_push($args, '--repo-root', $this->repo, '--allow-unsigned', ...$options);
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SAND_DB_URL' => $this->url] + getenv());
        self::assertIsResource($process);

        return $process;
    }

    private function plainPackage(string $app, string $version): string
    {
        $zip = $this->dir . '/plain-' . $app . '-' . $version . '.zip';
        PackageKit::releaseZip($zip, $app, ['version' => $version]);

        return $zip;
    }

    private function migrationPackage(string $app, string $version, string $sql): string
    {
        $zip = $this->dir . '/migration-' . $app . '-' . $version . '.zip';
        $driver = $this->isMysql() ? 'mysql' : 'pgsql';
        $directory = 'database/migrations';
        $header = "-- target_version: {$version}\n-- change_kind: compatible\n-- 迁移版本（release_version）：{$version}\n";
        $files = [
            '0001_create_items.sql' => $header . $sql . "\n",
            '0001_create_items.down.sql' => $header . "DROP TABLE sand_alpha_items;\n",
        ];
        $entries = ["plugin/{$app}/{$directory}/schema-contract.json" => PackageKit::migrationSchemaContract(
            $app,
            $driver,
            $files,
            [$driver === 'mysql' ? 'table:mysql.sand_alpha_items' : 'table:public.sand_alpha_items'],
        )];
        foreach ($files as $name => $content) {
            $entries["plugin/{$app}/{$directory}/{$name}"] = $content;
        }
        PackageKit::releaseZip($zip, $app, [
            'version' => $version,
            'databases' => [$driver],
            'migrations' => ['namespace' => $app, 'directories' => [$driver => $directory]],
        ], $entries);

        return $zip;
    }

    /** @return array<string, mixed> */
    private static function migrationSpec(string $app): array
    {
        $directory = 'database/migrations';

        return ['migrations' => ['namespace' => $app, 'directories' => ['pgsql' => $directory, 'mysql' => $directory]]];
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
            'namespace' => PluginNamingGuard::expectedPhpNamespace($app),
            'source_dir' => 'src',
            'table_prefix' => PluginNamingGuard::expectedTablePrefix($app),
        ] + $extra);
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

    private function connect(): Connection
    {
        return DriverManager::getConnection(DatabaseUrlParser::parse($this->url));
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
