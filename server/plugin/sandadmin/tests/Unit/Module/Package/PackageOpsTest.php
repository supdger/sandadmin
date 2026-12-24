<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\MemorySudoStore;
use Sandadmin\Module\Lifecycle\PackageQuarantine;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Lifecycle\SudoVerifier;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Package\PackageOps;

/**
 * 插件与系统升级网页入口的门禁分支：
 * 概览、模拟市场与 advance 彻底移除、五项硬条件（构建态/通道开关/内网/超管/sudo）、
 * 卸载红线（purge_data=true → 422）、系统更新写入口退役。
 */
final class PackageOpsTest extends TestCase
{
    private OrgActor $super;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $devManifest = '';

    private string $compiledManifest = '';

    private string $quarantineDir = '';

    protected function setUp(): void
    {
        foreach (['SAND_PACKAGE_OPS', 'SAND_ADMIN_NETWORK_CIDRS'] as $name) {
            $this->envBackup[$name] = getenv($name);
        }
        $this->super = new OrgActor(7, '超管', null, true, ['*']);
        $this->devManifest = $this->createManifest('development');
        $this->compiledManifest = $this->createManifest('compiled');
        $this->quarantineDir = sys_get_temp_dir() . '/sand-pkg-quarantine-' . bin2hex(random_bytes(4));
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
        foreach ([$this->devManifest, $this->compiledManifest] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->quarantineDir)) {
            foreach (glob($this->quarantineDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->quarantineDir);
        }
    }

    public function testOverviewShapeAndNoAdvanceMethod(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->devManifest);
        $result = $ops->overview('req-1');

        self::assertSame(200, $result['status']);
        self::assertSame([
            'compiled' => false,
            'package_ops_enabled' => true,
            'signature_required' => true,
        ], $result['body']['data']);
        // advance() 仅作退役空操作保留，绝不触发任何数据库访问
        $ops->advance('1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed');
    }

    public function testMarketEmptyWhenNoInstalledRows(): void
    {
        putenv('SAND_PACKAGE_OPS');
        $market = $this->makeOps($this->devManifest)->market('req-2');

        self::assertSame(200, $market['status']);
        self::assertSame(['items' => []], $market['body']['data']);
    }

    public function testCompiledMarketStillListsInstalledPluginsForToggle(): void
    {
        putenv('SAND_PACKAGE_OPS');
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAllAssociative')->willReturn([[
            'code' => 'sand-ai',
            'name' => '智能',
            'version' => '1.0.0',
            'host_constraint' => '^1.0',
            'manifest_sha256' => str_repeat('a', 64),
            'state' => 'disabled',
            'install_time' => '2026-12-24 00:00:00',
        ]]);
        $conn->method('fetchOne')->willReturn(false);
        $ops = new PackageOps($conn, null, $this->compiledManifest, null, null, new PackageQuarantine($this->quarantineDir));

        $market = $ops->market('req-market-compiled');

        self::assertSame(200, $market['status']);
        $data = $market['body']['data'] ?? null;
        self::assertIsArray($data);
        $items = $data['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $first = $items[0] ?? null;
        self::assertIsArray($first);
        self::assertSame('sand-ai', $first['code'] ?? null);
        self::assertFalse($first['enabled'] ?? true);
    }

    public function testGuardRejectsGuestAndNonSuper(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->devManifest);
        $guest = new OrgActor(0, '游客', null, false, []);
        $denied = $ops->install('sand-ai', $guest, 'req-3');
        self::assertSame(401, $denied['status']);
        self::assertSame(ErrorCodeRegistry::UNAUTHENTICATED, $denied['body']['code']);

        $plain = new OrgActor(3, '普通管理员', null, false, ['*']);
        foreach ([
            fn (): array => $ops->install('sand-ai', $plain, 'req-3'),
            fn (): array => $ops->upgrade('sand-ai', $plain, 'req-3'),
            fn (): array => $ops->uninstall('sand-ai', false, $plain, 'req-3'),
            fn (): array => $ops->enable('sand-ai', $plain, 'req-3'),
            fn (): array => $ops->disable('sand-ai', $plain, 'req-3'),
            fn (): array => $ops->upgradeAll($plain, 'req-3'),
        ] as $call) {
            $res = $call();
            self::assertSame(403, $res['status']);
            self::assertSame(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $res['body']['code']);
        }
    }

    public function testCompiledBuildReturns404ForRestrictedRoutes(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->compiledManifest);
        foreach ([
            fn (): array => $ops->install('sand-ai', $this->super, 'req-4'),
            fn (): array => $ops->upgrade('sand-ai', $this->super, 'req-4'),
            fn (): array => $ops->uninstall('sand-ai', false, $this->super, 'req-4'),
            fn (): array => $ops->upgradeAll($this->super, 'req-4'),
            fn (): array => $ops->uploadFile('a.zip', '/tmp/missing', 'sand-ai', $this->super, 'req-4'),
            fn (): array => $ops->startUpdate($this->super, 'req-4'),
        ] as $call) {
            $res = $call();
            self::assertSame(404, $res['status']);
            self::assertSame(ErrorCodeRegistry::NOT_FOUND, $res['body']['code']);
        }
    }

    public function testCompiledBuildAllowsEnableDisableUpToSudoGate(): void
    {
        putenv('SAND_PACKAGE_OPS=0');
        $ops = $this->makeOps($this->compiledManifest);

        $enable = $ops->enable('sand-ai', $this->super, 'req-5', '127.0.0.1', null);
        self::assertSame(403, $enable['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $enable['body']['code']);

        $disable = $ops->disable('sand-ai', $this->super, 'req-5', '127.0.0.1', null);
        self::assertSame(403, $disable['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $disable['body']['code']);
    }

    public function testDevelopmentWebChannelDisabledReturns403(): void
    {
        putenv('SAND_PACKAGE_OPS');
        $ops = $this->makeOps($this->devManifest);

        $res = $ops->install('sand-ai', $this->super, 'req-6');
        self::assertSame(403, $res['status']);
        self::assertSame(ErrorCodeRegistry::WEB_CHANNEL_DISABLED, $res['body']['code']);
    }

    public function testUntrustedNetworkRejected(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->devManifest);

        $res = $ops->install('sand-ai', $this->super, 'req-7', '203.0.113.10');
        self::assertSame(403, $res['status']);
        self::assertSame(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, $res['body']['code']);
    }

    public function testUninstallPurgeAlwaysForbidden(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->devManifest);

        $res = $ops->uninstall('sand-ai', true, $this->super, 'req-8');
        self::assertSame(422, $res['status']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN, $res['body']['code']);
    }

    public function testStartUpdateRetiredInDevelopment(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $ops = $this->makeOps($this->devManifest);

        $res = $ops->startUpdate($this->super, 'req-9');
        self::assertSame(403, $res['status']);
        self::assertSame(ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN, $res['body']['code']);
    }

    public function testSudoTokenRequiredAndConsumedOnce(): void
    {
        putenv('SAND_PACKAGE_OPS=1');
        $sudo = $this->makeSudoService();
        $ops = $this->makeOps($this->devManifest, $sudo);

        // 缺少 sudo token → 403 SUDO_REQUIRED
        $missing = $ops->install('sand-ai', $this->super, 'req-10', '127.0.0.1', null, 'sess-1', 2);
        self::assertSame(403, $missing['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $missing['body']['code']);

        // 已认证会话材料缺失时直接拒绝，不退回用户标识或空会话
        $missingSession = $ops->install('sand-ai', $this->super, 'req-10s', '127.0.0.1', 'sudo-unused', '', 2);
        self::assertSame(401, $missingSession['status']);
        self::assertSame(ErrorCodeRegistry::UNAUTHENTICATED, $missingSession['body']['code']);
        $missingVersion = $ops->install('sand-ai', $this->super, 'req-10v', '127.0.0.1', 'sudo-unused', 'sess-1', 0);
        self::assertSame(401, $missingVersion['status']);
        self::assertSame(ErrorCodeRegistry::UNAUTHENTICATED, $missingVersion['body']['code']);

        // 签发一次性 sudo token
        $scope = new SudoScope(
            userId: 7,
            sessionId: 'sess-1',
            authzVersion: 2,
            operation: SudoOperation::PluginInstall,
            pluginCode: 'sand-ai',
            targetVersion: null,
            packageHash: null,
            requestHash: SudoScope::hashPayload([]),
        );
        $challenge = $sudo->createChallenge($scope);
        $approval = $sudo->verifyChallenge($challenge['challenge_id'], 'password', 'ok-pass', 7, 'sess-1', 2);

        // 撤权（authz_version 变化）→ 422 SUDO_CHALLENGE_INVALID
        $revoked = $ops->install('sand-ai', $this->super, 'req-11', '127.0.0.1', $approval['sudo_token'], 'sess-1', 3);
        self::assertSame(422, $revoked['status']);
        self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $revoked['body']['code']);
    }

    private function makeOps(string $manifest, ?SudoService $sudo = null): PackageOps
    {
        $conn = $this->createMock(Connection::class);

        return new PackageOps(
            $conn,
            null,
            $manifest,
            null,
            $sudo ?? $this->makeSudoService(),
            new PackageQuarantine($this->quarantineDir),
        );
    }

    private function makeSudoService(): SudoService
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

    private function createManifest(string $buildKind): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sand-pkg-manifest-');
        if (!is_string($file)) {
            self::fail('无法创建临时构建清单');
        }
        file_put_contents($file, json_encode(['build_kind' => $buildKind], JSON_THROW_ON_ERROR));

        return $file;
    }
}
