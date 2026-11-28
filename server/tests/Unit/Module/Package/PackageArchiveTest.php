<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PluginPackageManifest;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\PackageKit;

/** 发行 zip 检查与解包：sha256、条目红线、载荷布局、manifest 与落盘。 */
final class PackageArchiveTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            self::fail('无法创建临时目录');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testFixtureZipInspectsClean(): void
    {
        $file = $this->zip('hello');
        PackageKit::fixtureZip($file, 'sand-hello');

        $seen = PackageArchive::inspect($file, null);

        self::assertSame([], $seen['problems']);
        self::assertSame('plugin/sand-hello/', $seen['payload']);
        self::assertSame('sand-hello', $seen['manifest']?->app);
    }

    public function testSha256MatchPasses(): void
    {
        $file = $this->zip('hello');
        PackageKit::fixtureZip($file, 'sand-hello');
        $digest = hash_file('sha256', $file);
        self::assertIsString($digest);

        $seen = PackageArchive::inspect($file, $digest);

        self::assertSame([], $seen['problems']);
    }

    public function testSha256MismatchReportsIntegrityProblem(): void
    {
        $file = $this->zip('hello');
        PackageKit::fixtureZip($file, 'sand-hello');

        $seen = PackageArchive::inspect($file, str_repeat('0', 64));

        self::assertNull($seen['manifest']);
        $text = implode("\n", $seen['problems']);
        self::assertStringContainsString('sha256', $text);
        // 只声称完整性校验没过，不出现验签字样
        self::assertStringNotContainsString('签名', $text);
    }

    public function testMissingManifestReportsProblem(): void
    {
        $file = $this->zip('nomanifest');
        PackageKit::makeZip($file, ['plugin/sand-hello/app/x.php' => '<?php']);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNotEmpty($seen['problems']);
    }

    public function testBadManifestReportsProblems(): void
    {
        $file = $this->zip('badmanifest');
        PackageKit::fixtureZip($file, 'sand-hello', '{"app": "Bad!!"}');

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNotEmpty($seen['problems']);
    }

    public function testDotDotEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/../evil.php' => 'x'], '..');
    }

    public function testAbsolutePathEntryRejected(): void
    {
        $this->assertRejected(['/abs/evil.php' => 'x'], '绝对路径');
    }

    public function testVendorEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/vendor/pkg/a.php' => 'x'], 'vendor');
    }

    public function testNodeModulesEntryRejected(): void
    {
        $this->assertRejected(['web/node_modules/pkg/index.js' => 'x'], 'node_modules');
    }

    public function testBannedSqlEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/install.sql' => 'select 1'], 'install.sql');
        $this->assertRejected(['update.sql' => 'select 1'], 'update.sql');
    }

    public function testEnvEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/.env' => 'SECRET=1'], '.env');
    }

    public function testPharEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/app.phar' => 'x'], '.phar');
    }

    public function testBothPayloadLayoutsRejected(): void
    {
        $file = $this->zip('both');
        PackageKit::fixtureZip($file, 'sand-hello', null, ['server/app/x.php' => '<?php']);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['payload']);
        self::assertNotEmpty($seen['problems']);
    }

    public function testMissingPayloadRejected(): void
    {
        $file = $this->zip('empty');
        PackageKit::makeZip($file, ['manifest.json' => PackageKit::fixtureManifest('sand-hello')]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['payload']);
        self::assertNotEmpty($seen['problems']);
    }

    public function testPluginPrefixMustMatchManifestApp(): void
    {
        $file = $this->zip('mismatch');
        // zip 里是 plugin/sand-other/，清单写的是 sand-hello：两种载荷都不算
        $manifest = PackageKit::fixtureManifest('sand-hello');
        PackageKit::makeZip($file, [
            'manifest.json' => $manifest,
            'plugin/sand-other/app/x.php' => '<?php',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['payload']);
        self::assertNotEmpty($seen['problems']);
    }

    public function testServerPayloadAccepted(): void
    {
        $file = $this->zip('server');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'server/app/x.php' => '<?php',
            'server/contract/openapi.yaml' => 'openapi: 3.1.0',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertSame([], $seen['problems']);
        self::assertSame('server/', $seen['payload']);
    }

    public function testExtractWritesSubtreeAndRootManifest(): void
    {
        $file = $this->zip('hello');
        PackageKit::fixtureZip($file, 'sand-hello');
        $seen = PackageArchive::inspect($file, null);
        $manifest = $seen['manifest'];
        $payload = $seen['payload'];
        self::assertNotNull($manifest);
        self::assertNotNull($payload);

        $target = $this->dir . '/staged';
        PackageArchive::unpack($file, $payload, $target, $manifest);

        self::assertFileExists($target . '/manifest.json');
        self::assertFileExists($target . '/contract/openapi.yaml');
        self::assertFileExists($target . '/app/controller/NoteController.php');
        $written = file_get_contents($target . '/manifest.json');
        self::assertIsString($written);
        $parsed = PluginPackageManifest::parse($written);
        self::assertSame('sand-hello', $parsed['manifest']?->app);
    }

    public function testCaseVariantVendorRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/Vendor/pkg/a.php' => 'x'], 'Vendor');
    }

    public function testCaseVariantNodeModulesRejected(): void
    {
        $this->assertRejected(['web/NODE_MODULES/pkg/index.js' => 'x'], 'NODE_MODULES');
    }

    public function testCaseVariantInstallSqlRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/Install.SQL' => 'select 1'], 'Install.SQL');
    }

    public function testCaseVariantEnvRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/.ENV' => 'SECRET=1'], '.ENV');
    }

    public function testCaseVariantPharRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/APP.PHAR' => 'x'], '.PHAR');
    }

    public function testCaseVariantSoRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/LIB.SO' => 'x'], '.SO');
    }

    public function testPercentEncodedTraversalEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/%2e%2e/evil.php' => 'x'], '解码后');
    }

    public function testDoubleEncodedTraversalEntryRejected(): void
    {
        $this->assertRejected(['plugin/sand-hello/%252e%252e/evil.php' => 'x'], '解码后');
    }

    public function testBackslashEntryRejected(): void
    {
        $this->assertRejected(['plugin\\sand-hello\\evil.php' => 'x'], '反斜杠');
    }

    public function testEntryCountLimitRejected(): void
    {
        $entries = ['manifest.json' => PackageKit::fixtureManifest('sand-hello')];
        for ($i = 0; $i < 8; $i++) {
            $entries['plugin/sand-hello/f' . $i . '.php'] = '<?php';
        }
        $file = $this->zip('manyentries');
        PackageKit::makeZip($file, $entries);

        $seen = PackageArchive::inspect($file, null, ['max_entries' => 4]);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('条目数', implode("\n", $seen['problems']));
    }

    public function testTotalSizeLimitRejected(): void
    {
        $file = $this->zip('bigtotal');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            // 随机内容压缩率低，声明尺寸即实际尺寸
            'plugin/sand-hello/big.bin' => bin2hex(random_bytes(4096)),
        ]);

        $seen = PackageArchive::inspect($file, null, ['max_total_bytes' => 4096]);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('总大小', implode("\n", $seen['problems']));
    }

    public function testCompressionRatioLimitRejected(): void
    {
        $file = $this->zip('ratiobomb');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            // 全零内容压缩比数百倍，典型 zip bomb 形态
            'plugin/sand-hello/bomb.bin' => str_repeat('0', 200000),
        ]);

        $seen = PackageArchive::inspect($file, null, ['max_ratio' => 10.0]);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('压缩比', implode("\n", $seen['problems']));
    }

    public function testRatioBombRejectedAtDefaultLimits(): void
    {
        $file = $this->zip('ratiobomb-default');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/bomb.bin' => str_repeat('0', 200000),
        ]);

        // 缺省上限 100：200k 全零压缩比远超，正写包则远低于此
        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('压缩比', implode("\n", $seen['problems']));
    }

    public function testUnpackEnforcesLimitsAndCleansUp(): void
    {
        $file = $this->zip('limitunpack');
        PackageKit::fixtureZip($file, 'sand-hello');
        $seen = PackageArchive::inspect($file, null);
        $manifest = $seen['manifest'];
        $payload = $seen['payload'];
        self::assertNotNull($manifest);
        self::assertNotNull($payload);
        $target = $this->dir . '/staged-limited';

        try {
            // 合法包 + 测试小上限：unpack 自己的上限闸必须挡住，与 inspect 无关
            PackageArchive::unpack($file, $payload, $target, $manifest, ['max_entries' => 1]);
            self::fail('unpack 上限闸未拦住超限包');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('上限', $error->getMessage());
        }
    }

    public function testUnpackFailureCleansPartialTree(): void
    {
        // 载荷条目合法但 zip 根缺 manifest.json：条目已写出才发现，
        // 失败必须回收整个暂存目录，不留半成品
        $file = $this->zip('nomanifest-unpack');
        PackageKit::makeZip($file, [
            'plugin/sand-hello/app/x.php' => '<?php',
            'plugin/sand-hello/contract/openapi.yaml' => 'openapi: 3.1.0',
        ]);
        $raw = file_get_contents(PackageKit::fixtureDir('sand-hello') . '/manifest.json');
        self::assertIsString($raw);
        $parsed = PluginPackageManifest::parse($raw);
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);
        $target = $this->dir . '/staged-partial';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest);
            self::fail('缺清单的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('manifest.json', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testLegitMixedCaseNamesAccepted(): void
    {
        // 合法大写文件名不得误伤：只有名单变体与正写同罪
        $file = $this->zip('legitcase');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/App/Controller/NoteController.php' => '<?php',
            'plugin/sand-hello/contract/openapi.yaml' => 'openapi: 3.1.0',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertSame([], $seen['problems']);
        self::assertSame('plugin/sand-hello/', $seen['payload']);
    }

    private function zip(string $name): string
    {
        return $this->dir . '/' . $name . '.zip';
    }

    /** @param array<string, string> $extra */
    private function assertRejected(array $extra, string $needle): void
    {
        $file = $this->zip('rejected-' . bin2hex(random_bytes(4)));
        PackageKit::fixtureZip($file, 'sand-hello', null, $extra);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNull($seen['payload']);
        self::assertStringContainsString($needle, implode("\n", $seen['problems']));
    }
}
