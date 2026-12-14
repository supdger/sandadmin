<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationLock;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

/**
 * 迁移执行器真库验证：空库 → 全部已发布迁移 → 回退到 0003 → 再升级到最新，
 * 外加失败记账/半成品库拒绝与会话锁冲突拒绝。
 * 需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4，方言由 URL scheme 决定；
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
    private static ?Connection $adminConn = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        $dbname = $params['dbname'] ?? '';
        if ($dbname === '' || preg_match('/^[a-z0-9_]+$/', $dbname) !== 1) {
            self::fail('SAND_TEST_DB_URL 库名非法');
        }
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
        self::$scratchDb = $dbname . '_migrunner';
        self::$adminConn = DriverManager::getConnection(self::adminParams());
        $exists = self::$adminConn->fetchOne(self::databaseExistsSql(), ['db' => self::$scratchDb]);
        if ($exists === 0 || $exists === '0') {
            self::$adminConn->executeStatement(
                'CREATE DATABASE ' . self::$scratchDb
            );
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$adminConn === null || self::$scratchDb === null) {
            return;
        }
        // PG 用 FORCE 踢掉残留会话；MySQL DROP DATABASE 没有 FORCE 变体，
        // 测试连接都已随 tearDown 关闭，普通 DROP 即可
        $drop = 'DROP DATABASE IF EXISTS ' . self::$scratchDb;
        if (self::$dialect === MigrationDialect::Postgres) {
            $drop .= ' WITH (FORCE)';
        }
        self::$adminConn->executeStatement($drop);
        self::$adminConn->close();
        self::$adminConn = null;
        self::$scratchDb = null;
        self::$dialect = null;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->conn = DriverManager::getConnection(
            self::dbParams(self::scratchName()),
        );
    }

    protected function tearDown(): void
    {
        // setUp 里 skip 时连接从未建立，不得对未初始化的连接做清理
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    public function testUpgradeDowngradeUpgradeCycle(): void
    {
        $this->resetSchema();
        $runner = $this->runner();

        $catalog = MigrationCatalog::load(['host' => self::migrationsDir()]);
        $versions = array_map(
            static fn (MigrationFile $file): string => $file->version,
            $catalog->forNamespace('host'),
        );
        $afterBaseline = array_values(array_filter(
            $versions,
            static fn (string $version): bool => $version > '0003',
        ));
        $expectedDown = array_reverse($afterBaseline);

        $report = $runner->upgrade();
        self::assertCount(count($versions), $report['executed']);
        self::assertTrue($this->tableExists('sand_system_schema_migration'));
        self::assertTrue($this->tableExists('sand_system_dict_item_ref'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'collected_time'));
        self::assertSame('16', $this->varcharLength('sand_system_announcement', 'level'));
        self::assertTrue($this->columnExists('sand_system_schedule', 'suspend_time'));
        self::assertTrue($this->columnExists('sand_system_session', 'credential_version'));
        self::assertTrue($this->tableExists('sand_system_api_token'));
        self::assertTrue($this->columnExists('sand_system_session', 'sudo_until_time'));
        self::assertTrue($this->columnExists('sand_system_session', 'access_scope'));
        self::assertTrue($this->columnExists('sand_system_role', 'must_enroll_mfa'));
        self::assertTrue($this->tableExists('sand_system_mfa_credential'));
        self::assertTrue($this->columnExists('sand_system_mfa_credential', 'credential_version'));
        self::assertTrue($this->tableExists('sand_system_mfa_recovery_code'));
        self::assertTrue($this->tableExists('sand_system_recovery_ticket'));
        self::assertTrue($this->tableExists('sand_system_password_history'));
        self::assertTrue($this->tableExists('sand_system_audit_event'));
        self::assertTrue($this->tableExists('sand_system_audit_chain_head'));
        self::assertTrue($this->tableExists('sand_system_audit_checkpoint'));
        self::assertTrue($this->tableExists('sand_system_audit_outbox'));
        self::assertTrue($this->tableExists('sand_system_audit_outbox_mutex'));
        self::assertTrue($this->columnExists('sand_system_task_run', 'lease_token'));
        self::assertTrue($this->columnExists('sand_system_schedule_run', 'fire_time'));
        self::assertTrue($this->tableExists('sand_system_upload_task'));
        self::assertTrue($this->tableExists('sand_system_upload_chunk'));
        self::assertTrue($this->tableExists('sand_ai_usage'));
        self::assertTrue($this->tableExists('sand_ai_tool_audit'));
        self::assertTrue($this->tableExists('sand_ai_confirmation'));
        self::assertTrue($this->tableExists('sand_ai_org_config'));
        self::assertTrue($this->tableExists('sand_ai_quota'));
        self::assertTrue($this->tableExists('sand_ai_quota_lease'));
        self::assertTrue($this->tableExists('sand_system_config_value'));
        self::assertTrue($this->tableExists('sand_system_config_event'));
        self::assertTrue($this->tableExists('sand_system_import_claim'));
        self::assertTrue($this->tableExists('sand_system_export_task'));
        self::assertTrue($this->tableExists('sand_open_api_key'));
        self::assertTrue($this->tableExists('sand_open_webhook_subscription'));
        self::assertTrue($this->tableExists('sand_open_webhook_delivery'));
        self::assertTrue($this->tableExists('sand_system_plugin_lifecycle'));
        self::assertTrue($this->tableExists('sand_system_login_captcha'));
        self::assertTrue($this->tableExists('sand_system_mfa_login_ticket'));
        self::assertTrue($this->tableExists('sand_system_task_log'));
        self::assertTrue($this->tableExists('sand_system_import_batch'));
        self::assertTrue($this->tableExists('sand_system_org'));
        self::assertTrue($this->tableExists('sand_system_org_member'));
        self::assertTrue($this->tableExists('sand_ai_conversation'));
        self::assertTrue($this->tableExists('sand_ai_message'));
        self::assertTrue($this->tableExists('sand_ai_tool_call'));
        self::assertFalse($this->taskLogIdIsDatabaseGenerated());

        // 真实 mfa_reset 吊销记录必须能随 0021 回退：回退先映射到旧约束可表示的
        // password_reset，revoked_time 保留，不能因枚举不兼容让整张会话表回退失败。
        $this->conn()->insert('sand_system_dept', ['name' => '迁移回退部']);
        $deptId = (int) $this->conn()->lastInsertId();
        $this->conn()->insert('sand_system_user', [
            'phone' => '13800019999',
            'nickname' => '迁移回退用户',
            'password_hash' => password_hash('migration-reset-password', PASSWORD_ARGON2ID),
            'dept_id' => $deptId,
        ]);
        $resetUserId = (int) $this->conn()->lastInsertId();
        $this->conn()->insert('sand_system_session', [
            'user_id' => $resetUserId,
            'token_hash' => hash('sha256', 'migration-mfa-reset-session'),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => self::dialect() === MigrationDialect::Mysql ? gmdate('Y-m-d H:i:s', time() + 3600) : gmdate('Y-m-d H:i:sP', time() + 3600),
            'revoked_time' => self::dialect() === MigrationDialect::Mysql ? gmdate('Y-m-d H:i:s') : gmdate('Y-m-d H:i:sP'),
            'revoked_reason' => 'mfa_reset',
        ]);

        $defaultOrgValue = $this->conn()->fetchOne("SELECT id FROM sand_system_org WHERE code = 'default'");
        $defaultOrgId = is_numeric($defaultOrgValue) ? (int) $defaultOrgValue : 0;
        self::assertGreaterThan(0, $defaultOrgId);
        $this->conn()->insert('sand_system_org', ['code' => 'org_migration_guard', 'name' => '迁移守卫组织', 'status' => 1]);
        $otherOrgId = (int) $this->conn()->lastInsertId();
        self::assertGreaterThan(0, $otherOrgId);
        $conversationId = SnowflakeRuntime::next();
        $this->conn()->insert('sand_ai_conversation', [
            'id' => $conversationId,
            'org_id' => $defaultOrgId,
            'user_id' => $resetUserId,
            'title' => '迁移组织守卫',
        ]);
        $this->conn()->insert('sand_ai_message', [
            'id' => SnowflakeRuntime::next(),
            'org_id' => $defaultOrgId,
            'conversation_id' => $conversationId,
            'role' => 'user',
            'content' => '同组织消息',
        ]);
        $crossOrgRejected = false;
        try {
            $this->conn()->insert('sand_ai_message', [
                'id' => SnowflakeRuntime::next(),
                'org_id' => $otherOrgId,
                'conversation_id' => $conversationId,
                'role' => 'user',
                'content' => '跨组织消息',
            ]);
        } catch (\Throwable) {
            $crossOrgRejected = true;
        }
        self::assertTrue($crossOrgRejected, '消息 org_id 与会话 org_id 不一致时数据库必须拒绝');

        $captchaRejected = false;
        try {
            $this->conn()->executeStatement(
                'INSERT INTO sand_system_login_captcha (id, captcha_key, centers_json, expire_time, create_time)'
                . ' VALUES (:id, :key, :centers, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                ['id' => SnowflakeRuntime::next(), 'key' => str_repeat('a', 64), 'centers' => '[]'],
            );
        } catch (\Throwable) {
            $captchaRejected = true;
        }
        self::assertTrue($captchaRejected, '验证码 expire_time 不大于 create_time 时数据库必须拒绝');

        $report = $runner->downgrade('host', '0003');
        self::assertSame(
            $expectedDown,
            array_map(static fn (array $item): string => $item['version'], $report['executed']),
        );
        self::assertFalse($this->tableExists('sand_system_dict_item_ref'));
        self::assertFalse($this->tableExists('sand_system_upload_task'));
        self::assertFalse($this->tableExists('sand_system_upload_chunk'));
        self::assertFalse($this->tableExists('sand_ai_usage'));
        self::assertFalse($this->tableExists('sand_ai_tool_audit'));
        self::assertFalse($this->tableExists('sand_ai_confirmation'));
        self::assertFalse($this->tableExists('sand_ai_org_config'));
        self::assertFalse($this->tableExists('sand_ai_quota'));
        self::assertFalse($this->tableExists('sand_ai_quota_lease'));
        self::assertFalse($this->tableExists('sand_system_config_value'));
        self::assertFalse($this->tableExists('sand_system_config_event'));
        self::assertFalse($this->tableExists('sand_system_import_claim'));
        self::assertFalse($this->tableExists('sand_system_export_task'));
        self::assertFalse($this->tableExists('sand_open_api_key'));
        self::assertFalse($this->tableExists('sand_open_webhook_subscription'));
        self::assertFalse($this->tableExists('sand_open_webhook_delivery'));
        self::assertFalse($this->tableExists('sand_system_plugin_lifecycle'));
        self::assertFalse($this->tableExists('sand_system_login_captcha'));
        self::assertFalse($this->tableExists('sand_system_mfa_login_ticket'));
        self::assertFalse($this->tableExists('sand_system_task_log'));
        self::assertFalse($this->tableExists('sand_system_import_batch'));
        self::assertFalse($this->tableExists('sand_system_org'));
        self::assertFalse($this->tableExists('sand_system_org_member'));
        self::assertFalse($this->tableExists('sand_ai_conversation'));
        self::assertFalse($this->tableExists('sand_ai_message'));
        self::assertFalse($this->tableExists('sand_ai_tool_call'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'sample_time'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'mem_used_bytes'));
        self::assertFalse($this->columnExists('sand_system_metric_sample', 'cpu_cores'));
        self::assertFalse($this->columnExists('sand_system_schedule', 'suspend_time'));
        self::assertFalse($this->columnExists('sand_system_task_run', 'lease_token'));
        self::assertFalse($this->columnExists('sand_system_schedule_run', 'fire_time'));
        self::assertFalse($this->tableExists('sand_system_audit_event'));
        self::assertFalse($this->tableExists('sand_system_audit_outbox'));
        self::assertSame('8', $this->varcharLength('sand_system_announcement', 'level'));
        self::assertFalse($this->columnExists('sand_system_session', 'credential_version'));
        self::assertFalse($this->tableExists('sand_system_api_token'));
        self::assertFalse($this->columnExists('sand_system_session', 'sudo_until_time'));
        self::assertFalse($this->columnExists('sand_system_session', 'access_scope'));
        self::assertFalse($this->columnExists('sand_system_role', 'must_enroll_mfa'));
        self::assertFalse($this->tableExists('sand_system_mfa_credential'));
        self::assertFalse($this->tableExists('sand_system_mfa_recovery_code'));
        self::assertFalse($this->tableExists('sand_system_recovery_ticket'));
        self::assertFalse($this->tableExists('sand_system_password_history'));
        $mapped = $this->conn()->fetchAssociative(
            'SELECT revoked_time, revoked_reason FROM sand_system_session WHERE token_hash = ?',
            [hash('sha256', 'migration-mfa-reset-session')],
        );
        self::assertIsArray($mapped);
        self::assertSame('password_reset', $mapped['revoked_reason']);
        self::assertNotNull($mapped['revoked_time']);

        $report = $runner->upgrade();
        self::assertCount(count($afterBaseline), $report['executed']);
        self::assertTrue($this->tableExists('sand_system_dict_item_ref'));
        self::assertTrue($this->tableExists('sand_system_upload_task'));
        self::assertTrue($this->columnExists('sand_system_metric_sample', 'collected_time'));
        self::assertTrue($this->columnExists('sand_system_task_run', 'lease_token'));
        self::assertTrue($this->columnExists('sand_system_schedule_run', 'fire_time'));
        self::assertTrue($this->columnExists('sand_system_session', 'credential_version'));
        self::assertTrue($this->tableExists('sand_system_api_token'));
        self::assertTrue($this->columnExists('sand_system_session', 'sudo_until_time'));
        self::assertTrue($this->columnExists('sand_system_session', 'access_scope'));
        self::assertTrue($this->columnExists('sand_system_role', 'must_enroll_mfa'));
        self::assertTrue($this->tableExists('sand_system_mfa_credential'));
        self::assertTrue($this->tableExists('sand_system_mfa_recovery_code'));
        self::assertTrue($this->tableExists('sand_system_recovery_ticket'));
        self::assertTrue($this->tableExists('sand_system_password_history'));
        self::assertTrue($this->tableExists('sand_system_audit_event'));
        self::assertTrue($this->tableExists('sand_system_audit_chain_head'));
        self::assertTrue($this->tableExists('sand_system_audit_checkpoint'));
        self::assertTrue($this->tableExists('sand_system_audit_outbox'));
        self::assertTrue($this->tableExists('sand_system_audit_outbox_mutex'));
        self::assertTrue($this->tableExists('sand_system_login_captcha'));
        self::assertTrue($this->tableExists('sand_system_mfa_login_ticket'));
        self::assertTrue($this->tableExists('sand_system_task_log'));
        self::assertTrue($this->tableExists('sand_system_import_batch'));
        self::assertTrue($this->tableExists('sand_system_org'));
        self::assertTrue($this->tableExists('sand_system_org_member'));
        self::assertTrue($this->tableExists('sand_ai_conversation'));
        self::assertTrue($this->tableExists('sand_ai_message'));
        self::assertTrue($this->tableExists('sand_ai_tool_call'));
        self::assertFalse($this->taskLogIdIsDatabaseGenerated());

        $status = $runner->status();
        self::assertSame([], $status['pending']);
        self::assertCount(count($versions), $status['rows']);
        foreach ($status['rows'] as $row) {
            self::assertSame('applied', $row->status);
            self::assertSame('up', $row->direction);
        }
    }

    public function testRecentMigrationFilesAreReentrant(): void
    {
        $this->resetSchema();
        $runner = $this->runner();
        $runner->upgrade();

        $files = [
            '0037_add_login_challenge_tables',
            '0038_add_task_run_logs',
            '0039_add_open_api_key_ops_fields',
            '0040_add_transfer_task_files',
            '0041_create_org_membership',
            '0042_create_ai_conversations',
        ];
        foreach ($files as $file) {
            $this->execSqlFile(self::migrationsDir() . '/' . $file . '.sql');
        }

        $runner->downgrade('host', '0036');
        foreach (array_reverse($files) as $file) {
            $this->execSqlFile(self::migrationsDir() . '/' . $file . '.down.sql');
        }
        self::assertFalse($this->tableExists('sand_ai_conversation'));
        self::assertFalse($this->tableExists('sand_system_login_captcha'));

        $runner->upgrade();
        self::assertTrue($this->tableExists('sand_ai_conversation'));
        self::assertTrue($this->tableExists('sand_system_login_captcha'));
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
        $runner = new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['bad' => $dir]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
        );

        try {
            $runner->upgrade();
            self::fail('坏迁移应抛出 MigrationFailedException');
        } catch (MigrationFailedException $exception) {
            // DDL 事务能力两边不同，失败文案必须按各自方言如实表述：
            // PG 整体回滚；MySQL 逐语句隐式提交、明示半成品风险
            if (self::dialect() === MigrationDialect::Mysql) {
                self::assertStringContainsString('DDL 逐语句隐式提交', $exception->getMessage());
            } else {
                self::assertStringContainsString('已整体回滚并记 failed', $exception->getMessage());
            }
        }
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE status = 'failed'"
        ));

        $this->expectException(MigrationConsistencyException::class);
        $runner->upgrade();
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

    private function runner(): MigrationRunner
    {
        return new MigrationRunner(
            $this->conn(),
            MigrationCatalog::load(['host' => self::migrationsDir()]),
            new ManualRecoveryPoint('integration-test'),
            'phpunit',
        );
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
     * 管理连接要建/删 scratch 库，不能连在 scratch 自己身上：
     * PG 走永远存在的 postgres 库；MySQL 没有对应内置业务库，沿用 URL 本身的库。
     *
     * @return Params
     */
    private static function adminParams(): array
    {
        $params = DatabaseUrlParser::parse(self::$url ?? '');
        if (($params['driver'] ?? '') === 'pdo_pgsql') {
            $params['dbname'] = 'postgres';
        }

        return $params;
    }

    /**
     * 库存在性检查：PG 数 pg_database，MySQL 数 information_schema.schemata。
     * 仅在 setUpBeforeClass 里、方言判定之后调用。
     */
    private static function databaseExistsSql(): string
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            return 'SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = :db';
        }

        return 'SELECT COUNT(*) FROM pg_database WHERE datname = :db';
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
        if (self::dialect() === MigrationDialect::Mysql) {
            // scratch 库整体是一次性用品，整库重建比逐表删除更能清掉视图等遗留对象；
            // 管理连接不在 scratch 上，DROP/CREATE 不涉及自删会话默认库
            self::assertNotNull(self::$adminConn);
            $scratch = self::scratchName();
            self::$adminConn->executeStatement('DROP DATABASE IF EXISTS ' . $scratch);
            self::$adminConn->executeStatement('CREATE DATABASE ' . $scratch);
            // 原 scratch 连接的默认库已随 DROP 消失，重建连接让会话落回新的空库
            $this->conn()->close();
            $this->conn = DriverManager::getConnection(self::dbParams($scratch));

            return;
        }
        $this->conn()->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn()->executeStatement('CREATE SCHEMA public');
    }

    private function execSqlFile(string $path): void
    {
        $sql = file_get_contents($path);
        self::assertIsString($sql);
        foreach (SqlStatementSplitter::split($sql) as $statement) {
            if (self::dialect() === MigrationDialect::Mysql) {
                $native = $this->conn()->getNativeConnection();
                self::assertInstanceOf(\PDO::class, $native);
                $native->exec($statement);
                continue;
            }
            $this->conn()->executeStatement($statement);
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

    private function taskLogIdIsDatabaseGenerated(): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            [$sql, $params] = $this->columnQuery('EXTRA', 'sand_system_task_log', 'id');
            $extra = $this->conn()->fetchOne($sql, $params);

            return is_string($extra) && str_contains(strtolower($extra), 'auto_increment');
        }
        [$sql, $params] = $this->columnQuery('is_identity', 'sand_system_task_log', 'id');
        $identity = $this->conn()->fetchOne($sql, $params);

        return is_string($identity) && strtoupper($identity) === 'YES';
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
}
