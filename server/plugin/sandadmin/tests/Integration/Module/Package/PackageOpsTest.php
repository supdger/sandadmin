<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\PackageGate;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Http\PackageController;
use Sandadmin\Http\SudoController;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LifecycleTask;
use Psr\Container\ContainerInterface;
use Webman\Config;
use Webman\Context;
use support\Request;
use support\Response;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Sandadmin\Tests\Integration\Support\LegacyIdFixture;
use Sandadmin\Tests\Support\JsonCanonical;
use Sandadmin\Tests\Support\LifecycleFixture;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 插件与系统升级网页入口的落库行为：目录、入队（RETURNING public_id::text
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

    public function testMarketReturnsCatalogEntry(): void
    {
        $this->opsOn();
        $items = $this->marketRows('req-3');

        self::assertCount(1, $items);
        $flow = $items[0];
        self::assertSame('flow', $flow['code']);
        self::assertSame('流程审批', $flow['name']);
        self::assertSame('1.0.0', $flow['version']);
        self::assertSame('1.1.0', $flow['latest_version']);
        self::assertFalse($flow['installed']);
        self::assertFalse($flow['upgrade_available']);
        self::assertSame('uninstalled', $flow['state']);
        self::assertNull($flow['task_state']);
    }

    public function testMarketFlagsInstalledAndUpgradeAvailable(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['target_code' => 'flow', 'state' => 'running']);
        $item = $this->marketRows('req-4')[0];

        self::assertTrue($item['installed']);
        self::assertTrue($item['upgrade_available'], '1.0.0 < 最新 1.1.0 时可升级');
        self::assertSame('installed', $item['state']);
        self::assertSame('running', $item['task_state'], '进行中的申请状态带出来');
    }

    public function testInstalledFiltersToInstalledOnly(): void
    {
        $this->opsOn();
        self::assertSame([], $this->installedRows('req-5'));
        $this->installPlugin('flow');
        self::assertCount(1, $this->installedRows('req-5'));
    }

    public function testShowPluginFoundAndMissing(): void
    {
        $this->opsOn();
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

    public function testInstallBusyWhenAnotherRequestRunning(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['state' => 'running']);
        $denied = $this->ops->install('flow', $this->super, 'req-8');

        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $denied['body']['code']);
    }

    public function testInstallUnknownAndAlreadyInstalled(): void
    {
        $this->opsOn();
        $denied = $this->ops->install('ghost', $this->super, 'req-9');
        self::assertSame(404, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_FOUND, $denied['body']['code']);

        $this->installPlugin('flow');
        $denied = $this->ops->install('flow', $this->super, 'req-9');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, $denied['body']['code']);
    }

    public function testUpgradeGuardBranches(): void
    {
        $this->opsOn();
        $denied = $this->ops->upgrade('ghost', $this->super, 'req-10');
        self::assertSame(404, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_FOUND, $denied['body']['code']);

        $denied = $this->ops->upgrade('flow', $this->super, 'req-10');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, $denied['body']['code']);

        $this->installPlugin('flow', '1.1.0');
        $denied = $this->ops->upgrade('flow', $this->super, 'req-10');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE, $denied['body']['code']);
    }

    public function testUpgradeIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $this->assertRejectedBeforeEnqueue($this->ops->upgrade('flow', $this->super, 'req-11'));
    }

    public function testUninstallRequiresInstalled(): void
    {
        $this->opsOn();
        $denied = $this->ops->uninstall('ghost', true, $this->super, 'req-12');
        self::assertSame(404, $denied['status']);

        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        $denied = $this->ops->uninstall('flow', true, $this->super, 'req-12');
        self::assertSame(404, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_FOUND, $denied['body']['code']);
    }

    public function testUninstallEnqueuesWithPurgeFlag(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $accepted = $this->ops->uninstall('flow', true, $this->super, 'req-13');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $row = $this->requestRow(OrgSql::str($data['request_id'] ?? null));
        self::assertSame('plugin_uninstall', $row['kind']);
        self::assertTrue(in_array($row['purge_data'], [true, 't', 1, '1'], true), 'purge_data 落库为真');
    }

    public function testUpgradeAllNeedsUpgradable(): void
    {
        $this->opsOn();
        $denied = $this->ops->upgradeAll($this->super, 'req-14');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::UPDATE_NOT_AVAILABLE, $denied['body']['code']);

        $this->installPlugin('flow', '1.1.0');
        $denied = $this->ops->upgradeAll($this->super, 'req-14');
        self::assertSame(409, $denied['status'], '已是最新同样算无可升级');
    }

    public function testUpgradeAllIsRejectedBeforeEnqueue(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $this->assertRejectedBeforeEnqueue($this->ops->upgradeAll($this->super, 'req-15'));
    }

    /** 走真实控制器入口：受理的请求能被唯一执行器认领到终态，未支持的请求不入队。 */
    public function testHttpEntryRejectsUnsupportedAndAcceptedRequestReleasesQueue(): void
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
            // 受理路径要求来源在受信任管理网络内：裸 Request 没有对端连接，
            // 不做替换时 getRemoteIp 恒为 0.0.0.0，必被网络边界拒绝。
            $post = static function (string $path, array $headers = [], string $body = '') use ($token): Request {
                /** @var array<string, string> $headers */
                $buffer = "POST {$path} HTTP/1.1\r\nHost: example.test\r\nCookie: " . SessionCookie::NAME . "={$token}\r\n";
                foreach ($headers as $name => $value) {
                    $buffer .= "{$name}: {$value}\r\n";
                }
                if ($body !== '') {
                    $buffer .= "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n";
                }
                $buffer .= "\r\n" . $body;

                return new class($buffer) extends Request {
                    public function getRemoteIp(): string
                    {
                        return '127.0.0.1';
                    }
                };
            };

            $denied = $controller->install($post('/api/admin/v1/plugins/flow/install'), 'flow');
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString(ErrorText::detail('package_web_unsupported'), $denied->rawBody());
            $denied = $controller->startUpdate($post('/api/admin/v1/system/update/start'));
            self::assertSame(403, $denied->getStatusCode());
            self::assertStringContainsString(ErrorText::detail('system_update_web_unsupported'), $denied->rawBody());
            $this->installPlugin('flow', '1.0.0');
            self::assertSame(403, $controller->upgrade($post('/api/admin/v1/plugins/flow/upgrade'), 'flow')->getStatusCode());
            self::assertSame(403, $controller->upgradeAll($post('/api/admin/v1/plugins/upgrade-all'))->getStatusCode());
            self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));

            // 网页卸载走一次性操作级二次验证：只有幂等键、没有有效凭据时按 SUDO_REQUIRED 拒绝且不入队，
            // 补齐与请求绑定一致的凭据后才受理。
            $clientKey = 'uninstall-flow-' . bin2hex(random_bytes(4));
            $rejected = $controller->uninstall($post('/api/admin/v1/plugins/flow/uninstall', [
                'Idempotency-Key' => $clientKey,
            ]), 'flow');
            self::assertSame(403, $rejected->getStatusCode());
            self::assertStringContainsString(ErrorCodeRegistry::SUDO_REQUIRED, $rejected->rawBody());
            self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));

            // 套件靠前用例挂载的短租约到这里可能已过期（CI 实测）：
            // 先停发固定复现该状态，再按集成口径重领后发号。
            SnowflakeRuntime::stop();
            IntegrationSnowflakeFactory::ensureRuntime();
            $sudoToken = $this->passSudoChallenge($post, $userId);

            // 前端补完二次验证后带同一幂等键重试：被拒的申请不消耗幂等键，重试必须受理。
            $accepted = $controller->uninstall($post('/api/admin/v1/plugins/flow/uninstall', [
                'Idempotency-Key' => $clientKey,
                'X-Sudo-Token' => $sudoToken,
            ]), 'flow');
            self::assertSame(200, $accepted->getStatusCode(), $accepted->rawBody());
            $queue = new DbalLifecycleQueue(self::$conn);
            $claimed = $queue->claim('executor-http', PHP_INT_MAX - 1);
            self::assertNotNull($claimed);
            // 本用例直接用队列收尾，不持真实租约；清掉别的用例留下的租约行
            self::$conn->executeStatement("DELETE FROM sand_system_lock WHERE lock_key = 'host.plugin.lifecycle'");
            $queue->finish($claimed->publicId, PHP_INT_MAX - 1, LifecycleTask::STATE_SUCCEEDED);
            self::assertSame([], $queue->listActive());
        } finally {
            Config::clear();
            Context::destroy();
            unset($GLOBALS['sandPackageContainer']);
            unlink($dir . '/container.php');
            unlink($dir . '/app.php');
            rmdir($dir);
        }
    }

    /**
     * 与前端同序走一遍挑战与核验接口，换取一次性凭据。
     *
     * @param \Closure(string, array<string, string>, string): Request $post
     */
    private function passSudoChallenge(\Closure $post, int $userId): string
    {
        $password = 'pw-' . bin2hex(random_bytes(8));
        self::$conn->executeStatement(
            'UPDATE sand_system_user SET password_hash = ? WHERE id = ?',
            [password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), $userId],
        );
        $sudo = new SudoController();
        $challenge = $this->acceptedBody($sudo->createChallenge($post('/api/admin/v1/security/sudo/challenges', [], (string) json_encode([
            'operation' => SudoOperation::PluginUninstall->value,
            'plugin_code' => 'flow',
            'target_version' => null,
            'package_sha256' => null,
            'request_hash' => SudoScope::hashPayload([]),
        ]))));
        $approval = $this->acceptedBody($sudo->verify($post('/api/admin/v1/security/sudo/verify', [], (string) json_encode([
            'challenge_id' => $challenge['challenge_id'] ?? null,
            'method' => 'password',
            'credential' => $password,
        ]))));
        self::assertIsString($approval['sudo_token'] ?? null);

        return $approval['sudo_token'];
    }

    /** @return array<mixed> */
    private function acceptedBody(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->rawBody());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['data'] ?? null);

        return $body['data'];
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
            self::assertSame(PackageGate::COMPILED_PLUGIN_MESSAGE, $denied['body']['message']);
        }
        $denied = $this->ops->upload('pack.json', '{"compiled":true,"code":"flow"}', $this->super, 'req-16');
        self::assertSame(403, $denied['status'], 'compiled 标记的包同样拒收');
        $denied = $this->ops->upload('pack.json', "abc\0def", $this->super, 'req-16');
        self::assertSame(403, $denied['status'], '前 512 字节含 NUL 按编译产物拒');
    }

    public function testUploadValidatesJson(): void
    {
        $this->opsOn();
        $denied = $this->ops->upload('pack.json', 'not-a-json', $this->super, 'req-17');
        self::assertSame(422, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, $denied['body']['code']);

        $denied = $this->ops->upload('pack.json', '{"code":"ghost"}', $this->super, 'req-17');
        self::assertSame(422, $denied['status'], '不在目录里的包按无效包拒');

        $this->installPlugin('flow');
        $denied = $this->ops->upload('pack.json', '{"code":"flow"}', $this->super, 'req-17');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, $denied['body']['code']);
    }

    public function testUpdateStatusWrapsBody(): void
    {
        $this->opsOn();
        $result = $this->ops->updateStatus('req-18');

        self::assertSame(200, $result['status']);
        $data = $result['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertArrayHasKey('current_version', $data);
        self::assertTrue($data['package_ops_enabled']);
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
            $accepted = $this->ops->uninstall('flow', false, $this->super, 'legacy-numbering');
            self::assertSame(200, $accepted['status']);
            $data = $accepted['body']['data'] ?? null;
            self::assertIsArray($data);
            $publicId = $data['request_id'] ?? null;
            self::assertIsString($publicId);
            $row = $this->requestRow($publicId);
            LegacyIdFixture::assertSnowflakeId($row['id'] ?? null);
            self::assertSame('plugin_uninstall', $row['kind']);
        } finally {
            LegacyIdFixture::restoreEnv($backup);
        }
    }

}
