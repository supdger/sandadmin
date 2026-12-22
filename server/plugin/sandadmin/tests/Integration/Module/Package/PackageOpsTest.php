<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Lifecycle\LifecycleHandler;
use Sandadmin\Module\Lifecycle\LifecycleWorker;
use Sandadmin\Module\Lifecycle\PackageQuarantine;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Tests\Integration\Support\LegacyIdFixture;
use Sandadmin\Tests\Support\IntegrationSudo;
use Sandadmin\Tests\Support\LifecycleFixture;
use Sandadmin\Tests\Support\UserFixture;

/**
 * 插件网页申请入口的双库落库行为：真实清单、sudo 单次凭据、幂等/单飞、
 * 上传隔离、网页 advance 零副作用，以及独立 LifecycleWorker 的认领与撤权复核。
 * 需要 SAND_TEST_DB_URL 指向已应用基线迁移的测试库；测试库即用即弃。
 */
final class PackageOpsTest extends TestCase
{
    private const PUBLIC_ID = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';

    private static Connection $conn;
    private static int $superId;
    private static string $repoRoot;
    private PackageOps $ops;
    private SudoService $sudo;
    private OrgActor $super;
    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向测试数据库');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$superId = UserFixture::ensureUser(self::$conn, '13900002007', '超管', '插件操作部');
        self::$repoRoot = sys_get_temp_dir() . '/sand-package-test-' . getmypid();
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
        if (isset(self::$repoRoot)) {
            self::removeTree(self::$repoRoot);
        }
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement('DELETE FROM sand_system_lifecycle_request');
        self::$conn->executeStatement('DELETE FROM sand_system_plugin');
        self::$conn->executeStatement("DELETE FROM sand_system_file WHERE purpose = 'package'");
        self::$conn->executeStatement('DELETE FROM sand_system_cache');
    }

    protected function setUp(): void
    {
        foreach (['SAND_PACKAGE_OPS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        self::wipe();
        self::$conn->executeStatement(
            'UPDATE sand_system_user SET is_super = true, authz_version = 1 WHERE id = ?',
            [self::$superId],
        );
        $this->sudo = IntegrationSudo::service(self::$conn);
        $this->ops = new PackageOps(
            self::$conn,
            self::$repoRoot,
            null,
            null,
            $this->sudo,
            new PackageQuarantine(self::$repoRoot . '/quarantine'),
        );
        $this->super = new OrgActor(self::$superId, '超管', null, true, ['*']);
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

    private function installPlugin(string $code = 'flow', string $version = '1.0.0', string $state = 'installed'): void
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

    /** @param array<string, mixed> $payload */
    private function sudoToken(
        SudoOperation $operation,
        string $pluginCode,
        array $payload,
        ?string $targetVersion = null,
        ?string $packageHash = null,
    ): string {
        return IntegrationSudo::token($this->sudo, new SudoScope(
            userId: self::$superId,
            sessionId: IntegrationSudo::SESSION_ID,
            authzVersion: IntegrationSudo::AUTHZ_VERSION,
            operation: $operation,
            pluginCode: $pluginCode,
            targetVersion: $targetVersion,
            packageHash: $packageHash,
            requestHash: SudoScope::hashPayload($payload),
        ));
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function installWithSudo(string $code, ?string $targetVersion, string $idempotencyKey): array
    {
        $payload = ['plugin_code' => $code, 'target_version' => $targetVersion];
        $token = $this->sudoToken(SudoOperation::PluginInstall, $code, $payload, $targetVersion);

        return $this->ops->install(
            $code,
            $this->super,
            'req-install',
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
            $idempotencyKey,
            $targetVersion,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function upgradeWithSudo(string $code, ?string $targetVersion, string $requestId): array
    {
        $payload = ['plugin_code' => $code, 'target_version' => $targetVersion];
        $token = $this->sudoToken(SudoOperation::PluginUpgrade, $code, $payload, $targetVersion);

        return $this->ops->upgrade(
            $code,
            $this->super,
            $requestId,
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
            null,
            $targetVersion,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function uninstallWithSudo(string $code, string $requestId): array
    {
        $payload = ['plugin_code' => $code, 'purge_data' => false];
        $token = $this->sudoToken(SudoOperation::PluginUninstall, $code, $payload);

        return $this->ops->uninstall(
            $code,
            false,
            $this->super,
            $requestId,
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
        );
    }

    public function testMarketReturnsOnlyRealRegisteredPlugins(): void
    {
        $this->opsOn();
        self::assertSame([], $this->marketRows('req-3'));
        $this->installPlugin('flow', '1.0.0', 'uninstalled');

        $items = $this->marketRows('req-3');
        self::assertCount(1, $items);
        $flow = $items[0];
        self::assertSame('flow', $flow['code']);
        self::assertSame('流程审批', $flow['name']);
        self::assertSame('1.0.0', $flow['version']);
        self::assertNull($flow['latest_version']);
        self::assertFalse($flow['installed']);
        self::assertFalse($flow['upgrade_available']);
        self::assertSame('uninstalled', $flow['state']);
        self::assertNull($flow['task_state']);
    }

    public function testMarketShowsRealTaskStateWithoutInventingUpgrade(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['target_code' => 'flow', 'state' => 'running']);
        $item = $this->marketRows('req-4')[0];

        self::assertTrue($item['installed']);
        self::assertFalse($item['upgrade_available'], '无真实远端版本证据时不得捏造可升级');
        self::assertSame('installed', $item['state']);
        self::assertSame('running', $item['task_state']);
    }

    public function testInstalledFiltersToInstalledOnly(): void
    {
        $this->opsOn();
        self::assertSame([], $this->installedRows('req-5'));
        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        self::assertSame([], $this->installedRows('req-5'));
        self::$conn->update('sand_system_plugin', ['state' => 'installed'], ['code' => 'flow']);
        self::assertCount(1, $this->installedRows('req-5'));
    }

    public function testShowPluginFoundAndMissing(): void
    {
        $this->opsOn();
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

    public function testWriteRequiresSudoToken(): void
    {
        $this->opsOn();
        $denied = $this->ops->install('flow', $this->super, 'req-sudo');

        self::assertSame(403, $denied['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $denied['body']['code']);
        self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));
    }

    public function testInstallEnqueuesRequestAndIdempotencyReplayReturnsSameRow(): void
    {
        $this->opsOn();
        $accepted = $this->installWithSudo('flow', '1.1.0', 'idem-install-1');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('queued', $data['state']);
        $publicId = $data['request_id'] ?? null;
        self::assertIsString($publicId);
        $row = $this->requestRow($publicId);
        self::assertSame('plugin_install', $row['kind']);
        self::assertSame('flow', $row['target_code']);
        self::assertSame('1.1.0', $row['to_version']);
        self::assertSame('queued', $row['state']);
        self::assertSame(1, OrgSql::int($row['authz_version'] ?? null));
        self::assertSame('idem-install-1', $row['request_id']);
        self::assertNull($row['executor_id']);

        $replayed = $this->installWithSudo('flow', '1.1.0', 'idem-install-1');
        self::assertSame(200, $replayed['status']);
        $replayedRequest = $replayed['body']['data'] ?? null;
        self::assertIsArray($replayedRequest);
        self::assertSame($publicId, $replayedRequest['request_id'] ?? null);
        self::assertSame(1, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));
    }

    public function testInstallBusyWhenAnotherRequestRunning(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['state' => 'running']);
        $denied = $this->installWithSudo('flow', null, 'idem-install-busy');

        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $denied['body']['code']);
    }

    public function testInstallAlreadyInstalledIsRejectedAfterSudo(): void
    {
        $this->opsOn();
        $this->installPlugin('flow');
        $denied = $this->installWithSudo('flow', null, 'idem-install-installed');

        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, $denied['body']['code']);
    }

    public function testUpgradeGuardBranches(): void
    {
        $this->opsOn();
        $denied = $this->upgradeWithSudo('flow', '1.1.0', 'req-10');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, $denied['body']['code']);

        $this->installPlugin('flow', '1.1.0');
        $denied = $this->upgradeWithSudo('flow', '1.1.0', 'req-10');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE, $denied['body']['code']);
    }

    public function testUpgradeEnqueuesRequest(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $accepted = $this->upgradeWithSudo('flow', '1.1.0', 'req-11');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $row = $this->requestRow(OrgSql::str($data['request_id'] ?? null));
        self::assertSame('plugin_upgrade', $row['kind']);
        self::assertSame('1.0.0', $row['from_version']);
        self::assertSame('1.1.0', $row['to_version']);
        self::assertSame(1, OrgSql::int($row['authz_version'] ?? null));
    }

    public function testUninstallRequiresInstalled(): void
    {
        $this->opsOn();
        $denied = $this->uninstallWithSudo('ghost', 'req-12');
        self::assertSame(404, $denied['status']);

        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        $denied = $this->uninstallWithSudo('flow', 'req-12');
        self::assertSame(404, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_NOT_FOUND, $denied['body']['code']);
    }

    public function testUninstallPurgeIsForbiddenBeforeSudo(): void
    {
        $this->opsOn();
        $denied = $this->ops->uninstall('flow', true, $this->super, 'req-purge');

        self::assertSame(422, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN, $denied['body']['code']);
        self::assertSame(0, OrgSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_lifecycle_request')));
    }

    public function testUninstallEnqueuesWithoutPurgeFlag(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0');
        $accepted = $this->uninstallWithSudo('flow', 'req-13');

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $row = $this->requestRow(OrgSql::str($data['request_id'] ?? null));
        self::assertSame('plugin_uninstall', $row['kind']);
        self::assertTrue(in_array($row['purge_data'], [false, 'f', 0, '0'], true), 'purge_data 落库为假');
    }

    public function testUpgradeAllWithoutRealUpgradeEvidence(): void
    {
        $this->opsOn();
        $token = $this->sudoToken(SudoOperation::PluginUpgrade, '*', ['action' => 'upgrade_all']);
        $denied = $this->ops->upgradeAll(
            $this->super,
            'req-14',
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
        );

        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::UPDATE_NOT_AVAILABLE, $denied['body']['code']);
    }

    public function testUploadRejectsCompiledArtifactsAndNonZipBytes(): void
    {
        $this->opsOn();
        foreach (['pack.phar', 'ext.so', 'PHAR.PHAR'] as $name) {
            $denied = $this->ops->upload($name, '{}', $this->super, 'req-16', '127.0.0.1', null, IntegrationSudo::SESSION_ID, 1, null, 'flow');
            self::assertSame(403, $denied['status'], $name);
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $denied['body']['code']);
        }
        $denied = $this->ops->upload('pack.json', "abc\0def", $this->super, 'req-16', '127.0.0.1', null, IntegrationSudo::SESSION_ID, 1, null, 'flow');
        self::assertSame(422, $denied['status']);
        $denied = $this->ops->upload('pack.zip', 'not-a-zip', $this->super, 'req-16', '127.0.0.1', null, IntegrationSudo::SESSION_ID, 1, null, 'flow');
        self::assertSame(422, $denied['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, $denied['body']['code']);
    }

    public function testUploadEnqueuesQuarantinedPackageWithoutWebSideEffects(): void
    {
        $this->opsOn();
        $bytes = "PK\x03\x04" . str_repeat('quarantine-me', 32);
        $packageHash = hash('sha256', $bytes);
        $payload = ['plugin_code' => 'flow', 'target_version' => null, 'package_sha256' => $packageHash];
        $token = $this->sudoToken(SudoOperation::PluginInstall, 'flow', $payload, null, $packageHash);

        $accepted = $this->ops->upload(
            'flow.zip',
            $bytes,
            $this->super,
            'req-upload',
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
            'idem-upload-1',
            'flow',
        );

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        $row = $this->requestRow(OrgSql::str($data['request_id'] ?? null));
        self::assertSame('plugin_install', $row['kind']);
        self::assertSame('upload', $row['source']);
        self::assertSame($packageHash, $row['package_sha256']);
        self::assertSame('idem-upload-1', $row['request_id']);
        self::assertGreaterThan(0, OrgSql::int($row['package_file_id'] ?? null));
        $file = self::$conn->fetchAssociative('SELECT * FROM sand_system_file WHERE id = ?', [$row['package_file_id']]);
        self::assertIsArray($file);
        $path = self::$repoRoot . '/quarantine/' . OrgSql::str($file['storage_key'] ?? '');
        self::assertFileExists($path);
        self::assertSame($packageHash, hash_file('sha256', $path));
        self::assertSame(0, OrgSql::int(self::$conn->fetchOne("SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'flow'")),'网页进程不得安装或登记插件账本');

        $this->ops->advance(OrgSql::str($data['request_id'] ?? null));
        self::assertSame('queued', self::$conn->fetchOne('SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?', [$data['request_id']]));
    }

    public function testAdvanceNeverProgressesRequestsInWebProcess(): void
    {
        $this->opsOn();
        LifecycleFixture::insert(self::$conn, self::PUBLIC_ID, ['state' => 'queued', 'progress' => 0]);

        $this->ops->advance('not-an-id');
        $this->ops->advance(self::PUBLIC_ID);
        $this->ops->advance(self::PUBLIC_ID);

        $row = $this->requestRow(self::PUBLIC_ID);
        self::assertSame('queued', $row['state']);
        self::assertSame(0, OrgSql::int($row['progress'] ?? null));
    }

    public function testLifecycleWorkerClaimsQueuedRequestAfterActorRecheck(): void
    {
        $this->opsOn();
        $accepted = $this->installWithSudo('flow', null, 'idem-worker-1');
        $acceptedRequest = $accepted['body']['data'] ?? null;
        self::assertIsArray($acceptedRequest);
        $publicId = OrgSql::str($acceptedRequest['request_id'] ?? null);
        $handler = new class implements LifecycleHandler {
            /** @var array<string, mixed>|null */
            public ?array $row = null;

            public function execute(array $requestRow): array
            {
                $this->row = $requestRow;

                return ['ok' => true, 'stage' => 'done', 'error_code' => null, 'error_message' => null, 'rolled_back' => false];
            }
        };

        $worker = new LifecycleWorker(self::$conn, $handler, 'worker-integration-1');
        $outcome = $worker->tick();

        self::assertNotNull($outcome);
        self::assertSame('succeeded', $outcome['state']);
        self::assertSame($publicId, $handler->row['public_id'] ?? null);
        $row = $this->requestRow($publicId);
        self::assertSame('succeeded', $row['state']);
        self::assertSame('worker-integration-1', $row['executor_id']);
        self::assertSame(100, OrgSql::int($row['progress'] ?? null));
    }

    public function testLifecycleWorkerCancelsWhenActorAuthorizationVersionChanged(): void
    {
        $this->opsOn();
        $accepted = $this->installWithSudo('flow', null, 'idem-worker-2');
        $acceptedRequest = $accepted['body']['data'] ?? null;
        self::assertIsArray($acceptedRequest);
        $publicId = OrgSql::str($acceptedRequest['request_id'] ?? null);
        self::$conn->executeStatement('UPDATE sand_system_user SET authz_version = 2 WHERE id = ?', [self::$superId]);
        $handler = new class implements LifecycleHandler {
            public bool $called = false;

            public function execute(array $requestRow): array
            {
                $this->called = true;

                return ['ok' => true, 'stage' => 'done', 'error_code' => null, 'error_message' => null, 'rolled_back' => false];
            }
        };

        $worker = new LifecycleWorker(self::$conn, $handler, 'worker-integration-2');
        $outcome = $worker->tick();

        self::assertNotNull($outcome);
        self::assertSame('cancelled', $outcome['state']);
        self::assertFalse($handler->called, '撤权后绝不能执行业务操作');
        $row = $this->requestRow($publicId);
        self::assertSame('cancelled', $row['state']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $row['error_code']);
    }

    public function testLegacyNumberingCompatibility(): void
    {
        $backup = LegacyIdFixture::enableLeased();
        try {
            $this->opsOn();
            $accepted = $this->installWithSudo('flow', null, 'legacy-numbering');
            self::assertSame(200, $accepted['status']);
            $data = $accepted['body']['data'] ?? null;
            self::assertIsArray($data);
            $publicId = $data['request_id'] ?? null;
            self::assertIsString($publicId);
            $row = $this->requestRow($publicId);
            LegacyIdFixture::assertSnowflakeId($row['id'] ?? null);
            self::assertSame('plugin_install', $row['kind']);
        } finally {
            LegacyIdFixture::restoreEnv($backup);
        }
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
