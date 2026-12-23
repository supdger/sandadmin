<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\BizKernel;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageOps;

/**
 * 插件生命周期收尾时的契约收集：冲突则申请 failed 并回到原状态，
 * 合法片段则照常落地元数据与产物。仓库用临时目录拼装（宿主契约 +
 * 夹具片段），不碰真实 server/plugin。需要 SAND_TEST_DB_URL。
 */
final class PackageContractLifecycleTest extends TestCase
{
    private const BAD_FRAGMENT = <<<'YAML'
        openapi: 3.1.0
        info: {title: bad, version: "0.1"}
        x-error-catalog:
          NOT_FOUND: {http_status: 404, summary: 重复声明宿主已登记的码}
        paths:
          /api/admin/v1/plugin/sand-bad/things:
            get:
              operationId: sandBadThingsIndex
              summary: 坏例子
              x-handler: 'SandBad\Http\ThingController::index'
              x-permission: sand_bad:thing:index
              x-error-codes: [NOT_FOUND]
              responses: {'200': {description: ok}}
        YAML;

    private static Connection $conn;
    private static BizKernel $kernel;
    private OrgActor $actor;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$kernel = BizKernel::fromConnection(self::$conn);
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
    }

    protected function setUp(): void
    {
        self::wipe();
        $this->actor = new OrgActor(0, '契约测试号', null, true, ['*']);
    }

    public function testContractConflictFailsInstallAndRollsBack(): void
    {
        $repo = $this->makeRepo();
        try {
            $this->writeFragment($repo, 'sand-bad', self::BAD_FRAGMENT);
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088001', 'pkgconflict', '契约冲突人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-conflict');
                $this->assertSame(200, $accepted['status']);
                $requestId = $this->requestId($accepted);
                $this->advanceToEnd($ops, $requestId);

                $row = self::$conn->fetchAssociative(
                    'SELECT state, stage, rolled_back, error_code, error_message'
                    . ' FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                );
                $this->assertIsArray($row);
                $this->assertSame('failed', $row['state']);
                $this->assertSame('契约冲突', $row['stage']);
                $this->assertSame('PLUGIN_CONTRACT_CONFLICT', $row['error_code']);
                $message = OrgSql::str($row['error_message'] ?? '');
                $this->assertStringContainsString('sand-bad', $message);
                $this->assertStringContainsString('NOT_FOUND', $message);
                $rolledBack = $row['rolled_back'];
                $this->assertTrue($rolledBack === true || $rolledBack === 't' || $rolledBack === '1' || $rolledBack === 1);
                // apply 没跑过：插件元数据一行都没有，临时仓也没落任何产物
                $this->assertSame(0, OrgSql::int(self::$conn->fetchOne(
                    "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'flow'",
                )));
                $this->assertFileDoesNotExist($repo . '/server/plugin/sandadmin/config/route.generated.php');
                $this->assertFileDoesNotExist($repo . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
                $this->assertFileDoesNotExist($repo . '/server/plugin/sand-bad/config/route.generated.php');
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testCleanFragmentInstallSucceedsAndWritesPluginRoutes(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088002', 'pkgcontract', '契约通过人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-contract-ok');
                $this->assertSame(200, $accepted['status']);
                $requestId = $this->requestId($accepted);
                $this->advanceToEnd($ops, $requestId);

                $this->assertSame('succeeded', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame('disabled', self::$conn->fetchOne(
                    "SELECT state FROM sand_system_plugin WHERE code = 'flow'",
                ));
                $registry = new DbalPluginRegistry(self::$conn);
                $this->assertFalse($registry->isExecutable('flow'));
                $this->finishUpgrade($ops, $owner, 'plugin_upgrade');
                $this->assertSame(['1.1.0', 'disabled', 'disabled'], $this->flowRow(), '升级不得启用已停用插件');

                self::$conn->executeStatement(
                    "UPDATE sand_system_plugin SET version = '1.0.0', active_release_id = ? WHERE code = 'flow'",
                    [self::releaseId('flow', '1.0.0')],
                );
                $registry->recordEnable('flow');
                $this->finishUpgrade($ops, $owner, 'plugin_upgrade_batch');
                $this->assertSame(['1.1.0', 'enabled', 'enabled'], $this->flowRow(), '升级不得停掉已启用插件');
                $list = file_get_contents($repo . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
                $this->assertIsString($list);
                $this->assertStringContainsString('plugin/sand-hello/config/route.php', $list);
                $this->assertFileExists($repo . '/server/plugin/sand-hello/config/route.generated.php');
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testReinstallAfterCliKeepUninstallReplacesPreservedRelease(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088003', 'pkgreinstall', '契约重装人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-reinstall-install');
                $this->assertSame(200, $accepted['status']);
                $this->advanceToEnd($ops, $this->requestId($accepted));
                $this->finishUpgrade($ops, $owner, 'plugin_upgrade');
                $upgradedRelease = self::releaseId('flow', '1.1.0');
                $this->assertSame($upgradedRelease, self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ));

                (new DbalPluginRegistry(self::$conn))->recordUninstall('flow', false);
                $this->assertSame($upgradedRelease, self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ), 'CLI 共享账本保留卸载前发布指针');

                $reinstall = $ops->install('flow', $owner, 'req-pkg-reinstall-redo');
                $this->assertSame(200, $reinstall['status']);
                $requestId = $this->requestId($reinstall);
                $this->advanceToEnd($ops, $requestId);
                $this->assertSame('succeeded', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame(self::releaseId('flow', '1.0.0'), self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ));
                $this->assertSame('disabled', self::$conn->fetchOne(
                    "SELECT state FROM sand_system_plugin WHERE code = 'flow'",
                ));
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testStaleUninstallDoesNotRetireUpgradedRelease(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088004', 'pkgstaleuninstall', '契约旧卸载人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-stale-install');
                $this->assertSame(200, $accepted['status']);
                $this->advanceToEnd($ops, $this->requestId($accepted));
                $this->finishUpgrade($ops, $owner, 'plugin_upgrade');
                $upgradedRelease = self::releaseId('flow', '1.1.0');

                $stale = $ops->uninstall('flow', false, $owner, 'req-pkg-stale-uninstall');
                $this->assertSame(200, $stale['status']);
                $requestId = $this->requestId($stale);
                self::$conn->executeStatement(
                    'UPDATE sand_system_lifecycle_request SET previous_release_id = ? WHERE public_id = ?',
                    [self::releaseId('flow', '1.0.0'), $requestId],
                );
                $this->advanceToEnd($ops, $requestId);

                $this->assertSame('failed', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame($upgradedRelease, self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ), '过期卸载不得清掉升级后的发布指针');
                $this->assertSame('1.1.0', self::$conn->fetchOne(
                    "SELECT version FROM sand_system_plugin WHERE code = 'flow'",
                ));
                $this->assertNotSame('uninstalled', self::$conn->fetchOne(
                    "SELECT state FROM sand_system_plugin WHERE code = 'flow'",
                ));

                $purge = $ops->uninstall('flow', true, $owner, 'req-pkg-stale-purge');
                $this->assertSame(200, $purge['status']);
                $purgeRequestId = $this->requestId($purge);
                self::$conn->executeStatement(
                    'UPDATE sand_system_lifecycle_request SET previous_release_id = ? WHERE public_id = ?',
                    [self::releaseId('flow', '1.0.0'), $purgeRequestId],
                );
                $this->advanceToEnd($ops, $purgeRequestId);
                $this->assertSame('failed', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$purgeRequestId],
                ));
                $this->assertSame($upgradedRelease, self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ), '过期清数据卸载不得删掉升级后的插件');
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testUninstallQueuedBeforeUpgradeCommitDoesNotPassAsFresh(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088007', 'pkgraceuninstall', '竞态卸载人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-race-install');
                $this->assertSame(200, $accepted['status']);
                $this->advanceToEnd($ops, $this->requestId($accepted));

                $stale = $ops->uninstall('flow', false, $owner, 'req-pkg-race-uninstall');
                $this->assertSame(200, $stale['status']);
                $requestId = $this->requestId($stale);
                $upgradedRelease = self::releaseId('flow', '1.1.0');
                // 模拟升级恰好在校验后、登记前结案：登记读到新指针，但 from_version 仍是旧版。
                self::$conn->executeStatement(
                    "UPDATE sand_system_plugin SET version = '1.1.0', active_release_id = ? WHERE code = 'flow'",
                    [$upgradedRelease],
                );
                self::$conn->executeStatement(
                    'UPDATE sand_system_lifecycle_request SET previous_release_id = ? WHERE public_id = ?',
                    [$upgradedRelease, $requestId],
                );
                $this->advanceToEnd($ops, $requestId);

                $this->assertSame(['failed', 'STALE_VERSION'], self::$conn->fetchNumeric(
                    'SELECT state, error_code FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame(['1.1.0', $upgradedRelease], self::$conn->fetchNumeric(
                    "SELECT version, active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ), '版本已前进时，过期卸载不得按新指针继续删插件');
                $this->assertNotSame('uninstalled', self::$conn->fetchOne(
                    "SELECT state FROM sand_system_plugin WHERE code = 'flow'",
                ));
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testWebUpgradeAfterCliUpgradeUsesQueuedReleaseSnapshot(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088005', 'pkgcliupgrade', '契约离线升级人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-cli-upgrade-install');
                $this->assertSame(200, $accepted['status']);
                $this->advanceToEnd($ops, $this->requestId($accepted));

                (new DbalPluginRegistry(self::$conn))->recordInstall('flow', '流程审批', '1.0.5', str_repeat('c', 64));
                $this->assertSame(self::releaseId('flow', '1.0.0'), self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ), 'CLI 共享账本当前只升版本，不同步搬发布指针');

                $upgrade = $ops->upgrade('flow', $owner, 'req-pkg-cli-upgrade-web');
                $this->assertSame(200, $upgrade['status']);
                $requestId = $this->requestId($upgrade);
                $this->advanceToEnd($ops, $requestId);
                $this->assertSame('succeeded', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame(self::releaseId('flow', '1.1.0'), self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ));
            });
        } finally {
            self::removeTree($repo);
        }
    }

    public function testKeepUninstallAfterCliUpgradeUsesQueuedReleaseSnapshot(): void
    {
        $repo = $this->makeRepo();
        try {
            self::copyTree(self::fixtureDir('sand-hello'), $repo . '/server/plugin/sand-hello');
            $this->withPackageOpsEnabled(function () use ($repo): void {
                $owner = $this->ownerActor('13700088006', 'pkgcliuninstall', '契约离线卸载人');
                $ops = new PackageOps(self::$conn, $repo);
                $accepted = $ops->install('flow', $owner, 'req-pkg-cli-uninstall-install');
                $this->assertSame(200, $accepted['status']);
                $this->advanceToEnd($ops, $this->requestId($accepted));

                (new DbalPluginRegistry(self::$conn))->recordInstall('flow', '流程审批', '1.0.5', str_repeat('c', 64));
                $uninstall = $ops->uninstall('flow', false, $owner, 'req-pkg-cli-uninstall-web');
                $this->assertSame(200, $uninstall['status']);
                $requestId = $this->requestId($uninstall);
                $this->advanceToEnd($ops, $requestId);

                $this->assertSame('succeeded', self::$conn->fetchOne(
                    'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                    [$requestId],
                ));
                $this->assertSame('uninstalled', self::$conn->fetchOne(
                    "SELECT state FROM sand_system_plugin WHERE code = 'flow'",
                ));
                $this->assertNull(self::$conn->fetchOne(
                    "SELECT active_release_id FROM sand_system_plugin WHERE code = 'flow'",
                ));
            });
        } finally {
            self::removeTree($repo);
        }
    }

    private static function releaseId(string $code, string $version): string
    {
        return 'rel_' . substr(hash('sha256', $code . '@' . $version), 0, 32);
    }

    private function finishUpgrade(PackageOps $ops, OrgActor $owner, string $kind): void
    {
        $accepted = $kind === 'plugin_upgrade'
            ? $ops->upgrade('flow', $owner, 'req-pkg-' . $kind)
            : $ops->upgradeAll($owner, 'req-pkg-' . $kind);
        $this->assertSame(200, $accepted['status']);
        $requestId = $this->requestId($accepted);
        $this->advanceToEnd($ops, $requestId);
        $this->assertSame('succeeded', self::$conn->fetchOne(
            'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
            [$requestId],
        ));
    }

    /** @return list<mixed> */
    private function flowRow(): array
    {
        $row = self::$conn->fetchNumeric("SELECT version, state, desired_state FROM sand_system_plugin WHERE code = 'flow'");
        $this->assertIsArray($row);

        return $row;
    }

    /** @param array{status: int, body: array<string, mixed>} $response */
    private function requestId(array $response): string
    {
        $data = $response['body']['data'] ?? null;
        $this->assertIsArray($data);
        $id = $data['request_id'] ?? '';
        $this->assertIsString($id);
        $this->assertNotSame('', $id);

        return $id;
    }

    private function advanceToEnd(PackageOps $ops, string $requestId): void
    {
        for ($step = 0; $step < 10; $step++) {
            $ops->advance($requestId);
            $state = self::$conn->fetchOne(
                'SELECT state FROM sand_system_lifecycle_request WHERE public_id = ?',
                [$requestId],
            );
            if ($state === 'succeeded' || $state === 'failed') {
                return;
            }
        }
        $this->fail('生命周期没有走到终态');
    }

    private function ownerActor(string $phone, string $username, string $nickname): OrgActor
    {
        $dept = self::$kernel->depts->create(['name' => '契约测' . $username], $this->actor, 'req-' . $username . '-d', '127.0.0.1', null);
        $role = self::$kernel->roles->create(['name' => '契约测' . $username], $this->actor, 'req-' . $username . '-r', '127.0.0.1', null);
        $user = self::$kernel->users->create([
            'nickname' => $nickname,
            'phone' => $phone,
            'username' => $username,
            'password' => 'temp-pass-1',
            'dept_id' => $dept['id'],
            'role_ids' => [$role['id']],
        ], $this->actor, 'req-' . $username . '-u', '127.0.0.1', null);

        return new OrgActor(OrgSql::int($user['id']), $nickname, null, true, ['*']);
    }

    /** @param callable(): void $work */
    private function withPackageOpsEnabled(callable $work): void
    {
        $saved = getenv('SAND_PACKAGE_OPS');
        putenv('SAND_PACKAGE_OPS=1');
        try {
            $work();
        } finally {
            if (is_string($saved) && $saved !== '') {
                putenv('SAND_PACKAGE_OPS=' . $saved);
            } else {
                putenv('SAND_PACKAGE_OPS');
            }
        }
    }

    private function makeRepo(): string
    {
        $dir = sys_get_temp_dir() . '/contract-life-' . getmypid() . '-' . bin2hex(random_bytes(4));
        foreach (['contract', 'server/plugin'] as $sub) {
            if (!is_dir($dir . '/' . $sub) && !mkdir($dir . '/' . $sub, 0755, true)) {
                self::fail('无法创建临时仓目录 ' . $sub);
            }
        }
        if (!copy(self::repoRoot() . '/contract/openapi.yaml', $dir . '/contract/openapi.yaml')) {
            self::fail('无法复制宿主契约到临时仓');
        }

        return $dir;
    }

    private function writeFragment(string $repo, string $app, string $yaml): void
    {
        $dir = $repo . '/server/plugin/' . $app . '/contract';
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            self::fail('无法创建插件片段目录');
        }
        file_put_contents($dir . '/openapi.yaml', $yaml);
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 7);
    }

    private static function fixtureDir(string $app): string
    {
        return self::repoRoot() . '/server/plugin/sandadmin/tests/Fixtures/plugin/' . $app;
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !mkdir($to, 0755, true)) {
            self::fail('无法创建目录 ' . $to);
        }
        $items = scandir($from);
        if ($items === false) {
            self::fail('无法读取目录 ' . $from);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $src = $from . '/' . $item;
            $dst = $to . '/' . $item;
            if (is_dir($src)) {
                self::copyTree($src, $dst);
            } elseif (!copy($src, $dst)) {
                self::fail('无法复制 ' . $src);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement(
            "DELETE FROM sand_system_lifecycle_request WHERE requested_by IN"
            . " (SELECT id FROM sand_system_user WHERE phone LIKE '13700088%')",
        );
        self::$conn->executeStatement("DELETE FROM sand_system_plugin WHERE code = 'flow'");
        self::$conn->executeStatement("DELETE FROM sand_system_audit_log WHERE actor_name LIKE '契约%'");
        self::$conn->executeStatement("DELETE FROM sand_system_user WHERE phone LIKE '13700088%'");
        self::$conn->executeStatement("DELETE FROM sand_system_role WHERE name LIKE '契约测%'");
        self::$conn->executeStatement("DELETE FROM sand_system_dept WHERE name LIKE '契约测%'");
    }
}
