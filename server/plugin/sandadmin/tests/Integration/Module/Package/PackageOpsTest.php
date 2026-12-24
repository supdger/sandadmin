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
use Sandadmin\Tests\Support\PackageKit;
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
        self::$conn->executeStatement('DELETE FROM sand_system_session');
    }

    protected function setUp(): void
    {
        foreach (['SAND_PACKAGE_OPS', 'SAND_REPO_ROOT'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        self::wipe();
        self::$conn->executeStatement(
            'UPDATE sand_system_user SET is_super = true, authz_version = 1 WHERE id = ?',
            [self::$superId],
        );
        IntegrationSudo::ensureSession(self::$conn, self::$superId);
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
        putenv('SAND_REPO_ROOT=' . self::$repoRoot);
        $configDir = self::$repoRoot . '/server/plugin/sandadmin/config';
        if (!is_dir($configDir)) {
            mkdir($configDir, 0775, true);
        }
        copy(dirname(__DIR__, 4) . '/config/locks.php', $configDir . '/locks.php');
        $flowDir = self::$repoRoot . '/server/plugin/flow';
        if (!is_dir($flowDir)) {
            mkdir($flowDir, 0775, true);
        }
        file_put_contents($flowDir . '/manifest.json', json_encode([
            'app' => 'flow',
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['pgsql', 'mysql'],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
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


    private function validPackageBytes(): string
    {
        $zipFile = tempnam(sys_get_temp_dir(), 'sand-valid-package-');
        self::assertIsString($zipFile);
        try {
            PackageKit::makeZip($zipFile, [
                'manifest.json' => (string) json_encode([
                    'app' => 'flow',
                    'version' => '1.0.0',
                    'kernel_api_min' => '1.0.0',
                    'kernel_api_max' => '1.9.9',
                    'databases' => ['pgsql', 'mysql'],
                ], JSON_UNESCAPED_SLASHES),
                'server/index.php' => '<?php // fixture',
            ]);
            $bytes = file_get_contents($zipFile);
            self::assertIsString($bytes);

            return $bytes;
        } finally {
            if (is_file($zipFile)) {
                unlink($zipFile);
            }
        }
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
        $payload = $targetVersion === null ? [] : ['target_version' => $targetVersion];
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
    private function upgradeWithSudo(string $code, ?string $targetVersion, string $requestId, ?string $idempotencyKey = null): array
    {
        $payload = $targetVersion === null ? [] : ['target_version' => $targetVersion];
        $token = $this->sudoToken(SudoOperation::PluginUpgrade, $code, $payload, $targetVersion);

        return $this->ops->upgrade(
            $code,
            $this->super,
            $requestId,
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
            $idempotencyKey,
            $targetVersion,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function enableWithSudo(string $code, string $idempotencyKey, ?int $expectedStateVersion = null, string $reason = ''): array
    {
        $payload = [];
        if ($expectedStateVersion !== null) {
            $payload['expected_state_version'] = $expectedStateVersion;
        }
        if ($reason !== '') {
            $payload['reason'] = $reason;
        }
        $token = $this->sudoToken(SudoOperation::PluginEnable, $code, $payload);

        return $this->ops->enable(
            $code,
            $this->super,
            'req-enable-' . $idempotencyKey,
            '127.0.0.1',
            $token,
            IntegrationSudo::SESSION_ID,
            IntegrationSudo::AUTHZ_VERSION,
            $idempotencyKey,
            $expectedStateVersion,
            $reason,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function uninstallWithSudo(string $code, string $requestId): array
    {
        $payload = ['purge_data' => false];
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
        self::assertSame('enabled', $item['state']);
        self::assertSame('running', $item['task_state']);
    }

    public function testInstalledFiltersToInstalledOnly(): void
    {
        $this->opsOn();
        self::assertSame([], $this->installedRows('req-5'));
        $this->installPlugin('flow', '1.0.0', 'uninstalled');
        self::assertSame([], $this->installedRows('req-5'));
        self::$conn->update('sand_system_plugin', ['state' => 'disabled'], ['code' => 'flow']);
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

    public function testSameIdempotencyKeyWithDifferentOperationReturnsConflict(): void
    {
        $this->opsOn();
        $accepted = $this->installWithSudo('flow', '1.1.0', 'idem-cross-kind');
        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        self::$conn->executeStatement(
            "UPDATE sand_system_lifecycle_request SET state = 'succeeded', finish_time = CURRENT_TIMESTAMP WHERE public_id = ?",
            [OrgSql::str($data['request_id'] ?? null)],
        );
        $this->installPlugin('flow', '1.0.0', 'disabled');

        $denied = $this->upgradeWithSudo('flow', '1.1.0', 'req-cross-kind', 'idem-cross-kind');
        self::assertSame(409, $denied['status']);
        self::assertSame(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, $denied['body']['code']);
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
        $token = $this->sudoToken(SudoOperation::PluginUpgrade, '*', []);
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
        $bytes = $this->validPackageBytes();
        $packageHash = hash('sha256', $bytes);
        $payload = ['mode' => 'install', 'plugin_code' => 'flow', 'package_sha256' => $packageHash];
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
        $this->installPlugin('flow', '1.0.0', 'disabled');
        $accepted = $this->enableWithSudo('flow', 'idem-worker-1', 1, '人工确认启用');
        $acceptedJson = json_encode($accepted['body'], JSON_UNESCAPED_UNICODE);
        self::assertIsString($acceptedJson);
        self::assertSame(200, $accepted['status'], $acceptedJson);
        $acceptedRequest = $accepted['body']['data'] ?? null;
        self::assertIsArray($acceptedRequest);
        $publicId = OrgSql::str($acceptedRequest['request_id'] ?? null);

        $worker = new LifecycleWorker(self::$conn, null, 'worker-integration-1');
        $outcome = $worker->tick();

        self::assertNotNull($outcome);
        self::assertSame('succeeded', $outcome['state']);
        $row = $this->requestRow($publicId);
        self::assertSame('succeeded', $row['state']);
        self::assertSame('worker-integration-1', $row['executor_id']);
        self::assertSame(100, OrgSql::int($row['progress'] ?? null));
        self::assertSame(IntegrationSudo::SESSION_ID, OrgSql::str($row['session_id'] ?? null));
        self::assertSame(1, OrgSql::int($row['expected_state_version'] ?? null));
        self::assertSame('人工确认启用', OrgSql::str($row['reason'] ?? null));
        self::assertNotSame('', OrgSql::str($row['request_hash'] ?? null));
        self::assertGreaterThan(0, OrgSql::int($row['approval_id'] ?? 0));
        $state = self::$conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['flow']);
        self::assertSame('enabled', $state);
    }

    public function testLifecycleWorkerRejectsStaleExpectedStateVersion(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0', 'disabled');
        $accepted = $this->enableWithSudo('flow', 'idem-worker-stale', 999, '验收后启用');
        $acceptedJson = json_encode($accepted['body'], JSON_UNESCAPED_UNICODE);
        self::assertIsString($acceptedJson);
        self::assertSame(200, $accepted['status'], $acceptedJson);
        $acceptedRequest = $accepted['body']['data'] ?? null;
        self::assertIsArray($acceptedRequest);
        $publicId = OrgSql::str($acceptedRequest['request_id'] ?? null);

        $worker = new LifecycleWorker(self::$conn, null, 'worker-integration-stale');
        $outcome = $worker->tick();

        self::assertNotNull($outcome);
        self::assertSame('failed', $outcome['state']);
        self::assertSame(ErrorCodeRegistry::STALE_VERSION, $outcome['error_code']);
        $row = $this->requestRow($publicId);
        self::assertSame(999, OrgSql::int($row['expected_state_version'] ?? null));
        self::assertSame('验收后启用', OrgSql::str($row['reason'] ?? null));
        self::assertSame('disabled', self::$conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['flow']));
    }

    public function testLifecycleWorkerCancelsWhenActorAuthorizationVersionChanged(): void
    {
        $this->opsOn();
        $this->installPlugin('flow', '1.0.0', 'disabled');
        $accepted = $this->enableWithSudo('flow', 'idem-worker-2');
        $acceptedJson = json_encode($accepted['body'], JSON_UNESCAPED_UNICODE);
        self::assertIsString($acceptedJson);
        self::assertSame(200, $accepted['status'], $acceptedJson);
        $acceptedRequest = $accepted['body']['data'] ?? null;
        self::assertIsArray($acceptedRequest);
        $publicId = OrgSql::str($acceptedRequest['request_id'] ?? null);
        self::$conn->executeStatement('UPDATE sand_system_user SET authz_version = 2 WHERE id = ?', [self::$superId]);

        $worker = new LifecycleWorker(self::$conn, null, 'worker-integration-2');
        $outcome = $worker->tick();

        self::assertNotNull($outcome);
        self::assertSame('cancelled', $outcome['state']);
        $row = $this->requestRow($publicId);
        self::assertSame('cancelled', $row['state']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $row['error_code']);
        $state = self::$conn->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', ['flow']);
        self::assertSame('disabled', $state, '撤权后绝不能执行启用操作');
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
