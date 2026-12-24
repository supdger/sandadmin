<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Lifecycle\MemorySudoStore;
use Sandadmin\Module\Lifecycle\PackageQuarantine;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Lifecycle\SudoVerifier;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Tests\Support\FakeNodeCommand;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;
use Sandadmin\Tests\Support\IdTestFactory;

/** PackageOps 双库 SQL 形状、幂等重放/冲突、单飞与运行清单测试（免真实库连接）。 */
final class PackageOpsDialectTest extends TestCase
{
    private const PUBLIC_ID = '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $devManifest = '';

    private string $quarantineDir = '';

    protected function setUp(): void
    {
        foreach ([
            'SAND_PACKAGE_OPS',
            'DB_LEGACY_SNOWFLAKE_MODE',
            'DB_LEGACY_SNOWFLAKE_FLOOR',
            'DB_LEGACY_SNOWFLAKE_EVIDENCE',
            'DB_LEGACY_SNOWFLAKE_TABLES',
            'DB_LEGACY_SNOWFLAKE_TASK_RUN',
            'DB_LEGACY_SNOWFLAKE_DRAIN_FILE',
        ] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        putenv('SAND_PACKAGE_OPS=1');
        putenv('DB_LEGACY_SNOWFLAKE_MODE');
        putenv('DB_LEGACY_SNOWFLAKE_FLOOR');
        putenv('DB_LEGACY_SNOWFLAKE_EVIDENCE');
        putenv('DB_LEGACY_SNOWFLAKE_TABLES');
        putenv('DB_LEGACY_SNOWFLAKE_TASK_RUN');
        putenv('DB_LEGACY_SNOWFLAKE_DRAIN_FILE');
        \Sandadmin\Infra\Id\LegacyIdPolicy::resetForTests();
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());

        $manifest = tempnam(sys_get_temp_dir(), 'sand-dialect-manifest-');
        if (!is_string($manifest)) {
            self::fail('无法创建临时构建清单');
        }
        file_put_contents($manifest, '{"build_kind":"development"}');
        $this->devManifest = $manifest;
        $this->quarantineDir = sys_get_temp_dir() . '/sand-dialect-quarantine-' . bin2hex(random_bytes(4));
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
        if ($this->devManifest !== '' && is_file($this->devManifest)) {
            unlink($this->devManifest);
        }
        if (is_dir($this->quarantineDir)) {
            foreach (glob($this->quarantineDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->quarantineDir);
        }
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }

    public function testInstallPostgresqlEnqueuesWithZeroPurgeAndAuthzVersion(): void
    {
        $connection = $this->mockConnection(false);
        $connection->expects($this->exactly(5))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(false, false, 1, false, false);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['public_id' => self::PUBLIC_ID]);
        $executed = null;
        $connection->expects($this->once())
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $params) use (&$executed, $result): Result {
                $executed = ['sql' => $sql, 'params' => $params];

                return $result;
            });

        $sudo = $this->sudoService();
        $browserPayload = [
            'target_version' => '1.0.0',
            'zip' => '/tmp/browser-controlled.zip',
            'allow_unsigned' => true,
            'signature' => '/tmp/browser-controlled.sig',
        ];
        $token = $this->issueToken($sudo, SudoOperation::PluginInstall, 'sand-ai', '1.0.0', null, $browserPayload);
        $ops = new PackageOps($connection, null, $this->devManifest, null, $sudo);

        $accepted = $ops->install('sand-ai', $this->actor(), 'req-pg', '127.0.0.1', $token, 'sess-1', 2, null, '1.0.0', $browserPayload);

        self::assertSame(200, $accepted['status']);
        $data = $accepted['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(self::PUBLIC_ID, $data['request_id'] ?? null);
        self::assertSame('queued', $data['state'] ?? null);
        self::assertIsArray($executed);
        self::assertSame(0, $executed['params']['purge'] ?? null);
        self::assertSame(2, $executed['params']['authz_version'] ?? null);
        $payloadJson = $executed['params']['payload'] ?? null;
        self::assertIsString($payloadJson);
        $executorPayload = json_decode($payloadJson, true);
        self::assertIsArray($executorPayload);
        self::assertSame(SudoScope::hashPayload($browserPayload), $executorPayload['request_hash'] ?? null);
        self::assertArrayNotHasKey('zip', $executorPayload);
        self::assertArrayNotHasKey('allow_unsigned', $executorPayload);
        self::assertArrayNotHasKey('signature', $executorPayload);
        self::assertStringContainsString('CAST(:items AS', $executed['sql']);
        self::assertStringEndsWith('"public_id"', $executed['sql']);
    }

    public function testUninstallMysqlEnqueuesKeepOnly(): void
    {
        $connection = $this->mockConnection(true);
        $connection->expects($this->exactly(5))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(false, '1.0.0', 1, false, false);
        $insert = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$insert): int {
                $insert = ['sql' => $sql, 'params' => $params];

                return 1;
            });
        $connection->expects($this->once())->method('lastInsertId')->willReturn(84);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['public_id' => self::PUBLIC_ID]);
        $connection->expects($this->once())->method('executeQuery')->willReturn($result);

        $sudo = $this->sudoService();
        $token = $this->issueToken($sudo, SudoOperation::PluginUninstall, 'sand-ai', null, null, ['purge_data' => false]);
        $ops = new PackageOps($connection, null, $this->devManifest, null, $sudo);

        $accepted = $ops->uninstall('sand-ai', false, $this->actor(), 'req-mysql', '127.0.0.1', $token, 'sess-1', 2);

        self::assertSame(200, $accepted['status']);
        self::assertIsArray($insert);
        self::assertSame(0, $insert['params']['purge'] ?? null);
    }

    public function testIdempotencyReplayAndConflict(): void
    {
        $connection = $this->mockConnection(false);
        $connection->method('fetchAssociative')->willReturn([
            'public_id' => self::PUBLIC_ID,
            'kind' => 'plugin_install',
            'target_code' => 'sand-ai',
            'to_version' => '1.0.0',
            'package_sha256' => null,
            'request_hash' => SudoScope::hashPayload(['target_version' => '1.0.0']),
            'state' => 'queued',
        ]);

        $sudo = $this->sudoService();
        $ops = new PackageOps($connection, null, $this->devManifest, null, $sudo);

        // 同键同体 → 重放原申请
        $tokenSame = $this->issueToken($sudo, SudoOperation::PluginInstall, 'sand-ai', '1.0.0', null, ['target_version' => '1.0.0']);
        $replayed = $ops->install('sand-ai', $this->actor(), 'req-idem-1', '127.0.0.1', $tokenSame, 'sess-1', 2, 'idem-key-1', '1.0.0');
        self::assertSame(200, $replayed['status']);
        $replayedBody = $replayed['body']['data'] ?? null;
        self::assertIsArray($replayedBody);
        self::assertSame(self::PUBLIC_ID, $replayedBody['request_id'] ?? null);

        // 同键异体 → 409 IDEMPOTENCY_KEY_REUSED
        $tokenDiff = $this->issueToken($sudo, SudoOperation::PluginInstall, 'sand-ai', '2.0.0', null, ['target_version' => '2.0.0']);
        $conflict = $ops->install('sand-ai', $this->actor(), 'req-idem-2', '127.0.0.1', $tokenDiff, 'sess-1', 2, 'idem-key-1', '2.0.0');
        self::assertSame(409, $conflict['status']);
        self::assertSame(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, $conflict['body']['code']);
    }

    public function testSingleFlightBusyReturns409(): void
    {
        $connection = $this->mockConnection(false);
        $connection->expects($this->once())->method('fetchOne')->willReturn(1);

        $sudo = $this->sudoService();
        $token = $this->issueToken($sudo, SudoOperation::PluginInstall, 'sand-ai', null, null, []);
        $ops = new PackageOps($connection, null, $this->devManifest, null, $sudo);

        $busy = $ops->install('sand-ai', $this->actor(), 'req-busy', '127.0.0.1', $token, 'sess-1', 2);
        self::assertSame(409, $busy['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_BUSY, $busy['body']['code']);
    }

    public function testRuntimeManifestMatchesContractSchema(): void
    {
        $connection = $this->mockConnection(false);
        $connection->method('fetchOne')->willReturn('5');
        $connection->method('fetchAllAssociative')->willReturn([
            ['code' => 'sand-ai', 'version' => '1.0.0', 'state' => 'enabled'],
        ]);

        $repoRoot = FileKit::scratchRoot();
        try {
            $pluginDir = $repoRoot . '/server/plugin/sand-ai';
            self::assertTrue(mkdir($pluginDir, 0755, true));
            file_put_contents($pluginDir . '/manifest.json', json_encode([
                'frontend' => ['entry' => 'plugin-web/sand-ai', 'route_prefix' => '/plugin/sand-ai'],
                'menus' => [[
                    'key' => 'home',
                    'path' => '/plugin/sand-ai',
                    'title' => '智能',
                    'permission' => 'sand_ai:page:read',
                ]],
                'workbench_cards' => [[
                    'key' => 'main',
                    'title' => '智能卡片',
                    'component' => 'MainCard',
                ]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $ops = new PackageOps($connection, $repoRoot, $this->devManifest);
            $res = $ops->runtimeManifest(4, 'req-rt');

            self::assertSame(200, $res['status']);
            $data = $res['body']['data'] ?? null;
            self::assertIsArray($data);
            self::assertSame(5, $data['state_version']);
            self::assertSame(4, $data['authz_version']);
            $assemblySha = $data['assembly_sha256'] ?? null;
            self::assertIsString($assemblySha);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $assemblySha);
            $plugins = $data['plugins'] ?? null;
            self::assertIsArray($plugins);
            self::assertCount(1, $plugins);
            $first = $plugins[0] ?? null;
            self::assertIsArray($first);
            self::assertSame('sand-ai', $first['app'] ?? null);
            self::assertSame('/api/admin/v1/plugin/sand-ai/', $first['route_prefix'] ?? null);
            self::assertSame('/plugin/sand-ai/', $first['frontend_route_prefix'] ?? null);
            self::assertSame('sand-ai', $first['frontend_entry'] ?? null);
            self::assertSame(['plugin:sand-ai', 'plugin:sand-ai:home'], $first['menu_keys'] ?? null);
            self::assertSame(['sand_ai.workbench_card'], $first['extension_slots'] ?? null);
        } finally {
            FileKit::removeTree($repoRoot);
        }
    }

    public function testUpdateStatusHasNoFakeVersion(): void
    {
        $connection = $this->mockConnection(false);
        $connection->method('fetchOne')->willReturn('"1.0.0"');

        $ops = new PackageOps($connection, null, $this->devManifest);
        $res = $ops->updateStatus('req-upd');

        self::assertSame(200, $res['status']);
        $data = $res['body']['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('1.0.0', $data['current_version']);
        self::assertNull($data['latest_version']);
        self::assertFalse($data['update_available']);
        self::assertTrue($data['online_update_retired']);
        self::assertSame([], $data['changes']);
    }

    public function testUploadFileQuarantinesZipAndRecordsFileMysql(): void
    {
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(new LeasedSnowflake(new SnowflakeGenerator(1), IdTestFactory::window(1), new FakeNodeCommand(), 10, getmypid() ?: 1));
        $sourceZip = tempnam(sys_get_temp_dir(), 'sand-upload-src-');
        self::assertIsString($sourceZip);
        $this->writePackageZip($sourceZip);
        $zipBytes = file_get_contents($sourceZip);
        self::assertIsString($zipBytes);

        try {
            $connection = $this->mockConnection(true);
            $connection->expects($this->exactly(5))
                ->method('fetchOne')
                ->willReturnOnConsecutiveCalls(false, false, 1, false, false);
            $connection->expects($this->exactly(2))
                ->method('executeStatement')
                ->willReturn(1);
            $connection->method('lastInsertId')->willReturn(91);
            $result = $this->createMock(Result::class);
            $result->method('fetchAssociative')->willReturn(['public_id' => self::PUBLIC_ID]);
            $connection->expects($this->once())->method('executeQuery')->willReturn($result);

            $hash = hash('sha256', $zipBytes);
            $sudo = $this->sudoService();
            $token = $this->issueToken(
                $sudo,
                SudoOperation::PluginInstall,
                'sand-ai',
                '1.0.0',
                $hash,
                ['mode' => 'install', 'plugin_code' => 'sand-ai', 'package_sha256' => $hash],
            );
            $ops = new PackageOps(
                $connection,
                null,
                $this->devManifest,
                null,
                $sudo,
                new PackageQuarantine($this->quarantineDir),
            );

            $res = $ops->uploadFile('sand-ai.zip', $sourceZip, 'sand-ai', $this->actor(), 'req-up', '127.0.0.1', $token, 'sess-1', 2, null, '1.0.0');
            self::assertSame(200, $res['status']);
            $resBody = $res['body']['data'] ?? null;
            self::assertIsArray($resBody);
            self::assertSame(self::PUBLIC_ID, $resBody['request_id'] ?? null);
        } finally {
            if (is_file($sourceZip)) {
                unlink($sourceZip);
            }
        }
    }


    public function testUploadFileRejectsMismatchedPackageIdentity(): void
    {
        $sourceZip = tempnam(sys_get_temp_dir(), 'sand-upload-src-');
        self::assertIsString($sourceZip);
        $this->writePackageZip($sourceZip);

        try {
            $ops = new PackageOps(
                $this->mockConnection(true),
                null,
                $this->devManifest,
                null,
                $this->sudoService(),
                new PackageQuarantine($this->quarantineDir),
            );

            $res = $ops->uploadFile('sand-ai-1.0.0.zip', $sourceZip, 'sand-ai-1-0-0', $this->actor(), 'req-up-bad', '127.0.0.1');

            self::assertSame(422, $res['status']);
            self::assertSame('PLUGIN_PACKAGE_INVALID', $res['body']['code'] ?? null);
        } finally {
            if (is_file($sourceZip)) {
                unlink($sourceZip);
            }
        }
    }

    /** @return Connection&MockObject */
    private function mockConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);

        return $connection;
    }


    private function writePackageZip(string $path, string $app = 'sand-ai'): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', json_encode([
            'app' => $app,
            'version' => '1.0.0',
            'kernel_api_min' => '1.0.0',
            'kernel_api_max' => '1.9.9',
            'databases' => ['mysql'],
        ], JSON_UNESCAPED_SLASHES) ?: '{}');
        $zip->addFromString('server/index.php', '<?php // fixture');
        $zip->close();
    }

    private function actor(): OrgActor
    {
        return new OrgActor(7, '超管', null, true, ['*']);
    }

    private function sudoService(): SudoService
    {
        $verifier = new class implements SudoVerifier {
            public function verify(int $userId, int $authzVersion, string $method, string $credential, \DateTimeImmutable $now): bool
            {
                return $credential === 'ok-pass';
            }

            public function availableMethods(int $userId): array
            {
                return ['password'];
            }
        };

        return new SudoService(new MemorySudoStore(), $verifier);
    }

    /** @param array<string, mixed> $payload */
    private function issueToken(
        SudoService $sudo,
        SudoOperation $operation,
        string $pluginCode,
        ?string $targetVersion,
        ?string $packageHash,
        array $payload,
    ): string {
        $scope = new SudoScope(
            userId: 7,
            sessionId: 'sess-1',
            authzVersion: 2,
            operation: $operation,
            pluginCode: $pluginCode,
            targetVersion: $targetVersion,
            packageHash: $packageHash,
            requestHash: SudoScope::hashPayload($payload),
        );
        $challenge = $sudo->createChallenge($scope);
        $approval = $sudo->verifyChallenge($challenge['challenge_id'], 'password', 'ok-pass', 7, 'sess-1', 2);

        return $approval['sudo_token'];
    }
}
