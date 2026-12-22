<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PackageSigningKit;

/**
 * 独立包执行器的真实数据库闭环：验签通过后才解包执行；
 * 契约冲突回滚文件与账本，合法片段登记真实插件账本并生成路由产物。
 * 仓库用临时目录拼装（宿主契约 + 夹具片段），不碰真实 server/plugin。需要 SAND_TEST_DB_URL。
 */
final class PackageContractLifecycleTest extends TestCase
{
    private const BAD_FRAGMENT = <<<'YAML'
        openapi: 3.1.0
        info: {title: bad, version: "0.1"}
        x-error-catalog:
          NOT_FOUND: {http_status: 404, summary: 重复声明宿主已登记的码}
        paths: {}
        YAML;

    private static Connection $conn;
    private string $dir = '';
    private string $repoDir = '';

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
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
        $this->dir = FileKit::scratchRoot();
        $this->repoDir = $this->dir . '/repo';
        foreach (['contract', 'server/plugin/sandadmin/config', 'work'] as $sub) {
            if (!mkdir($this->repoDir . '/' . $sub, 0755, true) && !is_dir($this->repoDir . '/' . $sub)) {
                self::fail('无法创建临时仓目录 ' . $sub);
            }
        }
        if (!copy(PackageKit::repoRoot() . '/contract/openapi.yaml', $this->repoDir . '/contract/openapi.yaml')) {
            self::fail('无法复制宿主契约到临时仓');
        }
        foreach (['package-trust-root.json', 'package-trust-test-keys.json'] as $trustFile) {
            if (!copy(
                PackageKit::repoRoot() . '/server/plugin/sandadmin/config/' . $trustFile,
                $this->repoDir . '/server/plugin/sandadmin/config/' . $trustFile,
            )) {
                self::fail('无法复制测试信任配置');
            }
        }
        if (file_put_contents($this->repoDir . '/server/build-manifest.json', '{"build_kind":"development"}') === false) {
            self::fail('无法写入临时构建清单');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
        }
        $this->dir = '';
        $this->repoDir = '';
    }

    public function testContractConflictFailsSignedInstallAndRollsBack(): void
    {
        $manifest = PackageKit::fixtureManifest('sand-hello', ['app' => 'sand-bad']);
        $zip = $this->dir . '/bad.zip';
        PackageKit::makeZip($zip, [
            'manifest.json' => $manifest,
            'plugin/sand-bad/contract/openapi.yaml' => self::BAD_FRAGMENT,
            'plugin/sand-bad/app/thing.php' => '<?php',
        ]);
        $signature = $this->sign($zip);

        $result = $this->executor()->install($zip, hash_file('sha256', $zip) ?: null, $signature);

        self::assertSame('failed', $result['result']);
        self::assertSame('collect', $result['stage']);
        self::assertTrue($result['sha256_verified']);
        self::assertTrue($result['signature_verified']);
        self::assertStringContainsString('NOT_FOUND', implode("\n", $result['problems']));
        self::assertDirectoryDoesNotExist($this->repoDir . '/server/plugin/sand-bad');
        self::assertSame('uninstalled', self::$conn->fetchOne(
            "SELECT state FROM sand_system_plugin WHERE code = 'sand-bad'",
        ), '安装回滚按 keep 口径回到 uninstalled，不删业务数据');
        $routes = $this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        if (is_file($routes)) {
            $content = file_get_contents($routes);
            self::assertIsString($content);
            self::assertStringNotContainsString('sand-bad', $content);
        }
    }

    public function testCleanSignedFragmentInstallSucceedsAndWritesPluginRoutes(): void
    {
        $zip = $this->dir . '/hello.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');
        $signature = $this->sign($zip);

        $result = $this->executor()->install($zip, hash_file('sha256', $zip) ?: null, $signature);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        self::assertSame('sand-hello', $result['app']);
        self::assertSame('0.1.0', $result['version']);
        self::assertTrue($result['sha256_verified']);
        self::assertTrue($result['signature_verified']);
        self::assertSame('0.1.0', self::$conn->fetchOne(
            "SELECT version FROM sand_system_plugin WHERE code = 'sand-hello' AND state = 'installed'",
        ));
        self::assertFileExists($this->repoDir . '/server/plugin/sand-hello/manifest.json');
        self::assertFileExists($this->repoDir . '/server/plugin/sand-hello/config/route.generated.php');
        $list = file_get_contents($this->repoDir . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        self::assertIsString($list);
        self::assertStringContainsString('plugin/sand-hello/config/route.php', $list);
    }

    public function testUnsignedPackageIsRejectedBeforeUnpackOrRegistryWrite(): void
    {
        $zip = $this->dir . '/unsigned.zip';
        PackageKit::fixtureZip($zip, 'sand-hello');

        $result = $this->executor()->install($zip, hash_file('sha256', $zip) ?: null);

        self::assertSame('failed', $result['result']);
        self::assertSame('signature', $result['stage']);
        self::assertFalse($result['signature_verified']);
        self::assertDirectoryDoesNotExist($this->repoDir . '/server/plugin/sand-hello');
        self::assertSame(0, OrgSql::int(self::$conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_plugin WHERE code = 'sand-hello'",
        )));
    }

    private function executor(): PackageExecutor
    {
        $dialect = SqlDialect::fromConnection(self::$conn);

        return new PackageExecutor(
            new DbalPluginRegistry(self::$conn),
            $this->repoDir,
            $this->repoDir . '/server/plugin',
            $this->dir . '/work',
            $dialect->isPostgresql() ? 'pgsql' : 'mysql',
            $this->repoDir . '/server/build-manifest.json',
        );
    }

    private function sign(string $zip): string
    {
        $bytes = file_get_contents($zip);
        self::assertIsString($bytes);
        $signature = $zip . '.sig';
        PackageSigningKit::writeSidecar($signature, PackageSigningKit::TEST_KID, PackageSigningKit::signWithTestKey($bytes));

        return $signature;
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement("DELETE FROM sand_system_lifecycle_request WHERE target_code IN ('sand-hello', 'sand-bad')");
        self::$conn->executeStatement("DELETE FROM sand_system_plugin WHERE code IN ('sand-hello', 'sand-bad')");
    }
}
