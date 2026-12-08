<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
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

    public function testForgedDeclaredSizeCaughtByTotalCap(): void
    {
        // 中央目录 uncompressed size 伪造为 100，实际解压约 3MiB：
        // 总大小上限必须按实际字节硬切断，且暂存目录整体回收
        $file = $this->zip('forged-cap');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/big.bin' => str_repeat("\0", 3 * 1024 * 1024),
        ]);
        PackageKit::forgeEntrySize($file, 'plugin/sand-hello/big.bin', 100);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-cap';

        try {
            // 比例上限放宽到不触发，单独验证总大小硬切断
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
                'max_total_bytes' => 1024 * 1024,
                'max_ratio' => 100000.0,
            ]);
            self::fail('伪造声明尺寸的 unpack 未被总大小上限拦住');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('解压总大小超过上限', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testForgedDeclaredSizeCaughtByRatio(): void
    {
        // 同类伪造：声明极小让 inspect 预检放行，压缩比必须按实际解压字节递增复核命中
        $file = $this->zip('forged-ratio');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/big.bin' => str_repeat("\0", 3 * 1024 * 1024),
        ]);
        PackageKit::forgeEntrySize($file, 'plugin/sand-hello/big.bin', 100);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-ratio';

        try {
            // 总大小放宽到不触发，压缩比测试小上限 10：3MiB 全零实际比约千倍
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
                'max_total_bytes' => 64 * 1024 * 1024,
                'max_ratio' => 10.0,
            ]);
            self::fail('伪造声明尺寸的 unpack 未被压缩比复核拦住');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('压缩比', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testForgedDeclaredSizeMismatchRejected(): void
    {
        // 不可压缩内容 + 伪造声明：比例与总大小都在限内时，
        // 单条写完的声明/实际复核仍必须拒
        $file = $this->zip('forged-mismatch');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/blob.bin' => random_bytes(300 * 1024),
        ]);
        PackageKit::forgeEntrySize($file, 'plugin/sand-hello/blob.bin', 100);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-mismatch';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
                'max_total_bytes' => 64 * 1024 * 1024,
                'max_ratio' => 100000.0,
            ]);
            self::fail('声明与实际不符的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('不符', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testForgedDeclaredSizeRejectedAtDefaultRatio(): void
    {
        // 缺省上限下同类伪造也必须被拒：3MiB 全零实际压缩比远超 100
        $file = $this->zip('forged-default');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/big.bin' => str_repeat("\0", 3 * 1024 * 1024),
        ]);
        PackageKit::forgeEntrySize($file, 'plugin/sand-hello/big.bin', 100);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-default';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest);
            self::fail('缺省上限下伪造声明尺寸的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertNotSame('', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testForgedCompSizeRejectedByAmplification(): void
    {
        // 只伪造 comp_size（985->30000）、不改 zip 实际字节、uncomp 声明诚实：
        // comp_size 是攻击者可控字段，archive amplification 口径下伪造它毫无意义，
        // 生产默认上限（不注入测试参数）即拒
        $file = $this->zip('forged-comp');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/big.bin' => str_repeat("\0", 1024 * 1024),
        ]);
        PackageKit::forgeEntryCompSize($file, 'plugin/sand-hello/big.bin', 30000);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-comp';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest);
            self::fail('伪造 comp_size 的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('压缩比', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testPaddingDilutesAmplificationRatio(): void
    {
        // padding 口径对照：归档注释真实增大 zip 文件体积（不是头部字段），
        // archive amplification 被真实稀释时按口径允许通过。
        // 该用例同时是辨别性证据：若分母误用 comp_size 合计（约几百字节），
        // 压缩比约数百倍必被拒；只有分母是真实文件字节才能通过
        $file = $this->zip('padded');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'plugin/sand-hello/data.bin' => str_repeat("\0", 300 * 1024),
        ], str_repeat('p', 60000));
        $zipFileBytes = filesize($file);
        self::assertIsInt($zipFileBytes);
        self::assertGreaterThan(60000, $zipFileBytes, 'padding 必须真实落进文件字节');
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-padded';

        // 300KB 实际解出 / 61KB+ 真实文件 ≈ 5 倍，测试上限 10 下按口径允许
        PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
            'max_total_bytes' => 64 * 1024 * 1024,
            'max_ratio' => 10.0,
        ]);

        self::assertFileExists($target . '/data.bin');
        self::assertSame(300 * 1024, filesize($target . '/data.bin'));
    }

    public function testForgedManifestSizeCountsIntoBudget(): void
    {
        // 根清单伪造声明尺寸（10）+ 实际约 10KB：必须计入同一总预算，
        // cap 4096 下拒绝且清理——验收者曾实测此形态落盘 14037 字节且成功
        $file = $this->zip('forged-manifest-cap');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello') . str_repeat(' ', 10000),
            'plugin/sand-hello/x.php' => str_repeat('a', 100),
        ]);
        PackageKit::forgeEntrySize($file, 'manifest.json', 10);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-forged-manifest';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
                'max_total_bytes' => 4096,
                'max_ratio' => 100000.0,
            ]);
            self::fail('根清单超预算的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('解压总大小超过上限', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testForgedManifestSizeMismatchRejected(): void
    {
        // 预算放宽时，根清单声明/实际复核仍必须拒
        $file = $this->zip('forged-manifest-mismatch');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello') . str_repeat(' ', 10000),
            'plugin/sand-hello/x.php' => str_repeat('a', 100),
        ]);
        PackageKit::forgeEntrySize($file, 'manifest.json', 10);
        $manifest = $this->helloManifest();
        $target = $this->dir . '/staged-manifest-mismatch';

        try {
            PackageArchive::unpack($file, 'plugin/sand-hello/', $target, $manifest, [
                'max_total_bytes' => 64 * 1024 * 1024,
                'max_ratio' => 100000.0,
            ]);
            self::fail('根清单声明与实际不符的 unpack 未被拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('不符', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($target, '失败回收后暂存目录不应残留');
    }

    public function testLegitManifestWithinBudgetAccepted(): void
    {
        // 合法包不误伤：预算内容纳载荷+清单时正常落盘
        $file = $this->zip('legit-budget');
        PackageKit::fixtureZip($file, 'sand-hello');
        $seen = PackageArchive::inspect($file, null);
        $manifest = $seen['manifest'];
        $payload = $seen['payload'];
        self::assertNotNull($manifest);
        self::assertNotNull($payload);
        $target = $this->dir . '/staged-legit-budget';

        PackageArchive::unpack($file, $payload, $target, $manifest, [
            'max_total_bytes' => 1024 * 1024,
            'max_ratio' => 100.0,
        ]);

        self::assertFileExists($target . '/manifest.json');
    }

    public function testMigrationsEntryRejected(): void
    {
        // 迁移执行器未实现：payload 子树里的 migrations 目录段必须拒收，
        // 且 error_code 固定为 PLUGIN_MIGRATIONS_FORBIDDEN 供机读区分
        $file = $this->zip('migrations');
        PackageKit::fixtureZip($file, 'sand-hello', null, [
            'plugin/sand-hello/migrations/0001_init.sql' => 'create table t(id int)',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNull($seen['payload']);
        self::assertStringContainsString('migrations', implode("\n", $seen['problems']));
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $seen['error_code']);
    }

    public function testMigrationsEntryOutsidePayloadRejected(): void
    {
        // 判定不限 payload 子树：包里任何位置出现 migrations 段都拒，口径零歧义
        $file = $this->zip('migrations-outside');
        PackageKit::fixtureZip($file, 'sand-hello', null, [
            'docs/migrations/notes.md' => 'x',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $seen['error_code']);
    }

    public function testServerPayloadMigrationsEntryRejected(): void
    {
        $file = $this->zip('server-migrations');
        PackageKit::makeZip($file, [
            'manifest.json' => PackageKit::fixtureManifest('sand-hello'),
            'server/app/x.php' => '<?php',
            'server/database/migrations/0001_init.sql' => 'create table t(id int)',
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['payload']);
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $seen['error_code']);
    }

    public function testManifestMigrationsFieldRejected(): void
    {
        // manifest 显式声明非空 migrations 字段同样算带迁移内容
        $file = $this->zip('manifest-migrations');
        $manifest = PackageKit::fixtureManifest('sand-hello', ['migrations' => ['0001_init.sql']]);
        PackageKit::fixtureZip($file, 'sand-hello', $manifest);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('migrations', implode("\n", $seen['problems']));
        self::assertSame(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, $seen['error_code']);
    }

    public function testManifestEmptyMigrationsFieldAllowed(): void
    {
        // 空数组视为未声明，不误伤
        $file = $this->zip('manifest-empty-migrations');
        $manifest = PackageKit::fixtureManifest('sand-hello', ['migrations' => []]);
        PackageKit::fixtureZip($file, 'sand-hello', $manifest);

        $seen = PackageArchive::inspect($file, null);

        self::assertSame([], $seen['problems']);
        self::assertNull($seen['error_code']);
    }

    public function testOtherProblemsKeepNullErrorCode(): void
    {
        // 非迁移类拒因不回填 error_code，保持向后兼容
        $file = $this->zip('rejected-other');
        PackageKit::fixtureZip($file, 'sand-hello', null, ['plugin/sand-hello/install.sql' => 'select 1']);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNull($seen['error_code']);
    }

    public function testValidSandPluginManifestAcceptedAndCopied(): void
    {
        $file = $this->zip('sand-plugin-valid');
        PackageKit::fixtureZip($file, 'sand-hello', null, ['sand-plugin.json' => $this->sandPluginDocument()]);

        $seen = PackageArchive::inspect($file, null);
        self::assertSame([], $seen['problems']);
        $manifest = $seen['manifest'];
        $payload = $seen['payload'];
        self::assertNotNull($manifest);
        self::assertNotNull($payload);
        self::assertSame('sand-hello', $seen['sand_manifest']?->app);

        $target = $this->dir . '/staged-sand-plugin';
        PackageArchive::unpack($file, $payload, $target, $manifest);

        self::assertFileExists($target . '/sand-plugin.json');
    }

    public function testInvalidSandPluginManifestRejectedBeforeExtract(): void
    {
        $file = $this->zip('sand-plugin-invalid');
        $bad = $this->sandPluginDocument([
            'permissions' => [
                'scopes' => [],
                'paths' => ['read' => ['server/../../etc'], 'write' => ['runtime']],
            ],
        ]);
        PackageKit::fixtureZip($file, 'sand-hello', null, ['sand-plugin.json' => $bad]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNull($seen['payload']);
        self::assertStringContainsString('路径穿越', implode("\n", $seen['problems']));
    }

    public function testPayloadSandPluginManifestRejected(): void
    {
        $file = $this->zip('sand-plugin-payload');
        PackageKit::fixtureZip($file, 'sand-hello', null, [
            'plugin/sand-hello/sand-plugin.json' => $this->sandPluginDocument(),
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertNull($seen['sand_manifest']);
        self::assertStringContainsString('只能放在 zip 根', implode("\n", $seen['problems']));
    }

    public function testPayloadSandPluginAliasRejected(): void
    {
        $file = $this->zip('sand-plugin-payload-alias');
        PackageKit::fixtureZip($file, 'sand-hello', null, [
            'plugin/sand-hello/./sand-plugin.json' => $this->sandPluginDocument(),
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('只能放在 zip 根', implode("\n", $seen['problems']));
    }

    public function testMismatchedSandPluginIdentityRejected(): void
    {
        $file = $this->zip('sand-plugin-mismatch');
        PackageKit::fixtureZip($file, 'sand-hello', null, [
            'sand-plugin.json' => $this->sandPluginDocument(['version' => '0.2.0']),
        ]);

        $seen = PackageArchive::inspect($file, null);

        self::assertNull($seen['manifest']);
        self::assertStringContainsString('版本不一致', implode("\n", $seen['problems']));
    }

    /** @param array<string, mixed> $overrides */
    private function sandPluginDocument(array $overrides = []): string
    {
        $data = [
            'schema_version' => 1,
            'app' => 'sand-hello',
            'version' => '0.1.0',
            'license' => 'MIT',
            'permissions' => [
                'scopes' => ['sand_hello:page:read'],
                'paths' => ['read' => ['server', 'web'], 'write' => ['runtime']],
            ],
            'requires' => new \stdClass(),
            'compatibility' => [
                'kernel' => '>=1.0.0 <2.0.0',
                'php' => '>=8.4.0 <9.0.0',
                'extensions' => [],
                'databases' => ['pgsql', 'mysql'],
            ],
            'hooks' => new \stdClass(),
        ];
        foreach ($overrides as $key => $value) {
            $data[$key] = $value;
        }
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);

        return $encoded;
    }

    private function helloManifest(): PluginPackageManifest
    {
        $parsed = PluginPackageManifest::parse(PackageKit::fixtureManifest('sand-hello'));
        $manifest = $parsed['manifest'];
        self::assertNotNull($manifest);

        return $manifest;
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
