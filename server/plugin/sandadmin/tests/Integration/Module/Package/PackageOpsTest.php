<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\PluginActivation;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Http\PackageController;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\RuntimeAssembly;
use Psr\Container\ContainerInterface;
use Webman\Config;
use Webman\Context;
use support\Request;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Sandadmin\Tests\Integration\Support\LegacyIdFixture;
use Sandadmin\Tests\Support\JsonCanonical;
use Sandadmin\Tests\Support\LifecycleFixture;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 插件与系统升级网页入口的落库行为：插件列表、运行清单、入队（RETURNING public_id::text
 * 与 CAST jsonb 是 PG 方言，只能在这里跑）、updateStatus 与 advance 推进。
 * 需要 SAND_TEST_DB_URL 指向已应用基线迁移的 PostgreSQL；
 * lifecycle_request 与插件行在 setUp 整清（测试库即用即弃）。
 */
final class PackageOpsTest extends TestCase
{
    private const PUBLIC_ID = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';

    private static Connection $conn;
    private static int $superId;
    private PackageOps $ops;
    private OrgActor $super;
    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$superId = UserFixture::ensureUser(self::$conn, '13900002007', '超管', '插件操作部');
        self::$conn->executeStatement('UPDATE sand_system_user SET is_super = TRUE WHERE id = ?', [self::$superId]);
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement('DELETE FROM sand_system_lifecycle_request');
        self::$conn->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'flow'");
    }

    protected function setUp(): void
    {
        foreach (['SAND_PACKAGE_OPS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        self::wipe();
        $this->ops = new PackageOps(self::$conn);
        $sessionId = $this->addSudoSession(self::$superId);
        $this->super = new OrgActor(self::$superId, '超管', null, true, ['*'], $sessionId);
    }

    private function addSudoSession(int $userId, ?string $token = null): int
    {
        self::$conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token ?? bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return (int) self::$conn->lastInsertId();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    private function opsOn(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
    }

    private function installPlugin(string $code = 'flow', string $version = '1.0.0', string $state = 'enabled'): void
    {
        self::$conn->insert('sand_system_plugin', [
            'code' => $code,
            'name' => '流程审批',
            'version' => $version,
            'host_constraint' => '^1.0',
            'manifest_sha256' => hash('sha256', $code . '-' . $version),
            'state' => $state,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($item as $name => $field) {
                if (is_string($name)) {
                    $row[$name] = $field;
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function marketRows(string $requestId): array
    {
        $data = $this->ops->market($requestId)['body']['data'] ?? null;
        self::assertIsArray($data);

        return self::rows($data['items'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function installedRows(string $requestId): array
    {
        $data = $this->ops->installed($requestId)['body']['data'] ?? null;
        self::assertIsArray($data);

        return self::rows($data['items'] ?? null);
    }

    /** @return array<string, mixed> */
    private function requestRow(string $publicId): array
    {
        $row = self::$conn->fetchAssociative(
            'SELECT * FROM sand_system_lifecycle_request WHERE public_id = ?',
            [$publicId],
        );
        self::assertIsArray($row);

        return $row;
    }

    public function testMarketReadsLedgerRow(): void
    {
        self::assertNotContains('flow', array_column($this->marketRows('req-3'), 'code'), '没有登记就不列出');
        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        $flow = $this->flowRow($this->marketRows('req-3'));

        self::assertSame('流程审批', $flow['name']);
        self::assertSame('1.0.0', $flow['version']);
        self::assertFalse($flow['installed']);
        self::assertSame('uninstalled', $flow['state']);
        self::assertNull($flow['task_state']);
        self::assertNull($flow['install_time']);
    }

    public function testMarketShowsRunningTask(): void
    {
        $this->installPlugin('flow', '1.0.0');
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['target_code' => 'flow', 'state' => 'running']);
        $flow = $this->flowRow($this->marketRows('req-4'));

        self::assertTrue($flow['installed']);
        self::assertFalse($flow['upgrade_available'], '没有在线来源，不提示可升级');
        self::assertFalse($flow['signature_verified'], '没登记签名人就不能显示已验签');
        self::assertSame('enabled', $flow['state']);
        self::assertSame('running', $flow['task_state'], '进行中的申请状态带出来');
        self::assertNotNull($flow['install_time']);
    }

    public function testInstalledFiltersToInstalledOnly(): void
    {
        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        self::assertNotContains('flow', array_column($this->installedRows('req-5'), 'code'));
        self::$conn->update('sand_system_plugin', ['state' => 'disabled'], ['code' => 'flow']);
        self::assertContains('flow', array_column($this->installedRows('req-5'), 'code'));
    }

    public function testRuntimeManifestFollowsLedger(): void
    {
        $this->installPlugin('flow', '1.0.0');
        $flow = $this->flowRow($this->runtimeRows(), 'app');
        self::assertSame('enabled', $flow['state']);
        self::assertSame('files_missing', $flow['derived_state'], '只登记账本、没有插件文件时如实报出');

        self::$conn->update('sand_system_plugin', ['state' => 'disabled'], ['code' => 'flow']);
        self::assertNotContains('flow', array_column($this->runtimeRows(), 'app'));
    }

    /** @return list<array<string, mixed>> */
    private function runtimeRows(): array
    {
        $data = $this->ops->runtimeManifest(
            new RuntimeAssembly('rel-now', str_repeat('a', 64)),
            new PluginActivation(),
            1,
            'req-5',
        )['body']['data'] ?? null;
        self::assertIsArray($data);

        return self::rows($data['plugins'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function flowRow(array $rows, string $key = 'code'): array
    {
        foreach ($rows as $row) {
            if ($row[$key] === 'flow') {
                return $row;
            }
        }
        self::fail('没有列出 flow');
    }

    public function testShowPluginFoundAndMissing(): void
    {
        $this->installPlugin('flow');
        $found = $this->ops->showPlugin('flow', 'req-6');
        self::assertSame(200, $found['status']);
        $data = $found['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('flow', $data['code']);

        $missing = $this->ops->showPlugin('ghost', 'req-6');
        self::assertSame(404, $missing['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_FOUND, $missing['body']['code']);
    }

    public function testInstallIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->assertRejectedBeforeEnqueue($this->ops->install('flow', $this->super, 'req-7'));
    }

    public function testInstallIsRejectedWhileAnotherRequestRuns(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['state' => 'running']);
        $denied = $this->ops->install('flow', $this->super, 'req-8');

        self::assertSame(403, $denied['status']);
        self::assertSame('running', $this->requestRow(self::PUBLIC_ID)['state'], '拒绝不碰别人的申请');
    }

    public function testUpgradeIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $this->assertRejectedBeforeEnqueue($this->ops->upgrade('flow', $this->super, 'req-11'));
    }

    public function testUninstallIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        foreach ([false, true] as $purge) {
            $this->assertRejectedBeforeEnqueue($this->ops->uninstall('flow', $purge, $this->super, 'req-13'));
        }
        self::assertSame('enabled', $this->flowState());
    }

    private function flowState(): mixed
    {
        return self::$conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['flow']);
    }

    public function testUpgradeAllIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $this->assertRejectedBeforeEnqueue($this->ops->upgradeAll($this->super, 'req-15'));
    }

    /** 走真实控制器入口：开关打开、超管会话有效时，全部写操作仍拒绝且不入队。 */
    public function testHttpEntryRejectsEveryWrite(): void
    {
        $this->opsOn();
        $userId = UserFixture::ensureUser(self::$conn, '13900002008', '网页超管', '插件操作部');
        self::$conn->executeStatement('UPDATE sand_system_user SET is_super = TRUE WHERE id = ?', [$userId]);
        $token = bin2hex(random_bytes(32));
        $this->addSudoSession($userId, $token);
        $dir = sys_get_temp_dir() . '/sand-package-http-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0700));
        // Config::load 只加载同目录带 app.php 的配置文件
        file_put_contents($dir . '/app.php', "<?php\nreturn [];\n");
        file_put_contents($dir . '/container.php', "<?php\nreturn \$GLOBALS['sandPackageContainer'];\n");
        $GLOBALS['sandPackageContainer'] = new class (self::connectionRegistry()) implements ContainerInterface {
            public function __construct(private readonly ConnectionRegistry $registry)
            {
            }

            public function get(string $id): ConnectionRegistry
            {
                return $this->registry;
            }

            public function has(string $id): bool
            {
                return $id === ConnectionRegistry::class;
            }
        };
        Config::clear();
        Config::load($dir);
        try {
            $controller = new PackageController();
            $post = static fn (string $path): Request => new Request(
                "POST {$path} HTTP/1.1\r\nHost: example.test\r\nCookie: " . SessionCookie::NAME . "={$token}\r\n\r\n",
            );

            $denied = $controller->install($post('/api/admin/v1/plugins/flow/install'), 'flow');
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString(ErrorText::detail('package_web_unsupported'), $denied->rawBody());
            $denied = $controller->startUpdate($post('/api/admin/v1/system/update/start'));
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString(ErrorText::detail('system_update_web_unsupported'), $denied->rawBody());
            $this->installPlugin('flow', '1.0.0');
            self::assertSame(403, $controller->upgrade($post('/api/admin/v1/plugins/flow/upgrade'), 'flow')->getStatusCode());
            self::assertSame(403, $controller->upgradeAll($post('/api/admin/v1/plugins/upgrade-all'))->getStatusCode());
            $denied = $controller->uninstall($post('/api/admin/v1/plugins/flow/uninstall'), 'flow');
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString(ErrorText::detail('package_web_unsupported'), $denied->rawBody());
            self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));
            self::assertSame('enabled', $this->flowState());
        } finally {
            Config::clear();
            Context::destroy();
            unset($GLOBALS['sandPackageContainer']);
            unlink($dir . '/container.php');
            unlink($dir . '/app.php');
            rmdir($dir);
        }
    }

    private static function connectionRegistry(): ConnectionRegistry
    {
        $url = (string) getenv('SAND_TEST_DB_URL');
        $params = DatabaseUrlParser::parse($url);
        $driver = (string) ($params['driver'] ?? '');
        $scheme = $driver === 'pdo_mysql' ? 'mysql' : 'pgsql';

        return ConnectionRegistry::fromDatabaseConfig([
            'connections' => ['default' => ['write' => ['url' => $url]]],
            'connection_definitions' => [[
                'name' => 'default',
                'owner' => 'host',
                'owner_plugin' => null,
                'driver' => $driver,
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.default.write',
                'migration_config_key' => null,
                'migration_target_key' => sprintf(
                    '%s://%s:%d/%s',
                    $scheme,
                    strtolower((string) ($params['host'] ?? '')),
                    (int) ($params['port'] ?? ($driver === 'pdo_mysql' ? 3306 : 5432)),
                    (string) ($params['dbname'] ?? ''),
                ),
                'connections_per_process' => 1,
            ]],
        ]);
    }

    /** @param array{status: int, body: array<string, mixed>} $response */
    private function assertRejectedBeforeEnqueue(array $response): void
    {
        self::assertSame(403, $response['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $response['body']['code']);
        self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));
    }

    public function testUploadRejectsCompiledArtifacts(): void
    {
        $this->opsOn();
        foreach (['pack.phar', 'ext.so', 'PHAR.PHAR'] as $name) {
            $denied = $this->ops->upload($name, '{}', $this->super, 'req-16');
            self::assertSame(403, $denied['status'], $name);
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $denied['body']['code']);
        }
        $denied = $this->ops->upload('pack.json', '{"compiled":true,"code":"flow"}', $this->super, 'req-16');
        self::assertSame(403, $denied['status'], 'compiled 标记的包同样拒收');
        $denied = $this->ops->upload('pack.json', "abc\0def", $this->super, 'req-16');
        self::assertSame(403, $denied['status'], '前 512 字节含 NUL 按编译产物拒');
    }

    public function testUpdateStatusWrapsBody(): void
    {
        $this->opsOn();
        $result = $this->ops->updateStatus('req-18');

        self::assertSame(200, $result['status']);
        $data = $result['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertArrayHasKey('current_version', $data);
        self::assertFalse($data['package_ops_enabled']);
        self::assertFalse($data['update_available']);
        self::assertFalse($data['compiled']);
    }

    public function testAdvanceIgnoresMalformedAndForeign(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['state' => 'queued', 'progress' => 0]);

        $this->ops->advance('not-an-id');
        $this->ops->advance('00000000-0000-4000-8000-000000000000');
        self::assertSame(
            'queued',
            self::$conn->fetchOne('SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?', [self::PUBLIC_ID]),
            '非法或未命中的编号不推动申请',
        );

        // 单飞约束同时只允许一张活动申请；外部执行器分支另起一张活动行。
        self::$conn->delete('sand_system_lifecycle_request', ['public_id' => self::PUBLIC_ID]);
        $other = 'aaaaaaaa-0000-4000-8000-000000000000';
        LifecycleFixture::insert(self::$conn, $other, ['state' => 'queued', 'progress' => 0, 'executor_id' => 'other-executor']);
        $this->ops->advance($other);
        self::assertSame(
            'queued',
            self::$conn->fetchOne('SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?', [$other]),
            '只推进本模块写下的申请',
        );
    }

    public function testAdvanceNeverFakeExecutesPluginRequest(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, [
            'kind' => 'plugin_install',
            'state' => 'queued',
            'progress' => 0,
            'executor_id' => null,
        ]);

        $this->ops->advance(self::PUBLIC_ID);
        $this->ops->advance(self::PUBLIC_ID);

        $row = $this->requestRow(self::PUBLIC_ID);
        self::assertSame('queued', $row['state'], '网页轮询不得伪造执行进度');
        self::assertSame(0, OrgSql::int($row['progress'] ?? null));
        self::assertNull($row['executor_id']);
    }

    public function testAdvanceNeverTurnsRunningRequestIntoFailure(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, [
            'kind' => 'plugin_install',
            'state' => 'running',
            'progress' => 90,
        ]);

        $this->ops->advance(self::PUBLIC_ID);

        $row = $this->requestRow(self::PUBLIC_ID);
        self::assertSame('running', $row['state']);
        self::assertNull($row['error_code'], '契约结果只能由真实执行器写入');
    }

    public function testAdvanceNeverFakeExecutesSystemUpgrade(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, [
            'kind' => 'system_upgrade',
            'target_code' => 'host',
            'state' => 'queued',
            'progress' => 0,
            'stage_key' => null,
        ]);

        $this->ops->advance(self::PUBLIC_ID);
        $row = $this->requestRow(self::PUBLIC_ID);
        self::assertSame('queued', $row['state']);
        self::assertNull($row['stage_key']);
        self::assertSame(0, OrgSql::int($row['progress'] ?? null));
    }

    public function testLegacyNumberingCompatibility(): void
    {
        $backup = LegacyIdFixture::enableLeased();
        try {
            $this->opsOn();
            $this->installPlugin('flow');
            // 网页写通道在 1.0 关闭：先确认不入队，编号兼容改从仍开放的命令行入队路径验证
            $this->assertRejectedBeforeEnqueue($this->ops->uninstall('flow', false, $this->super, 'legacy-numbering'));
            $task = (new DbalLifecycleQueue(self::$conn))->enqueue(
                'plugin_uninstall',
                'flow',
                'official',
                'legacy-numbering',
                hash('sha256', 'legacy-numbering'),
                'cli',
                'cli:phpunit',
                fromVersion: '1.0.0',
            );
            $row = $this->requestRow($task->publicId);
            LegacyIdFixture::assertSnowflakeId($row['id'] ?? null);
            self::assertSame('plugin_uninstall', $row['kind']);
        } finally {
            LegacyIdFixture::restoreEnv($backup);
        }
    }

}
