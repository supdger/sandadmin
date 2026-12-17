<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sandadmin\PluginScaffold\PluginChecker;
use Sandadmin\PluginScaffold\PluginDefinition;
use Sandadmin\PluginScaffold\PluginScaffolder;

final class PluginScaffolderTest extends TestCase
{
    /** @var list<string> */
    private array $testDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->testDirs as $dir) {
            $this->removeTree($dir);
        }
        $this->testDirs = [];
        parent::tearDown();
    }

    public function testGeneratedPluginPassesCheck(): void
    {
        $root = $this->makePlugin();
        $problems = (new PluginChecker())->check($root);

        self::assertSame([], $problems);
        self::assertFileExists($root . '/plugin.json');
        self::assertFileExists($root . '/manifest.json');
        self::assertFileExists($root . '/LICENSE');
        self::assertFileExists($root . '/migrations/0001_create_record.sql');
        self::assertFileExists($root . '/migrations/0001_create_record.down.sql');
        self::assertFileExists($root . '/migrations/mysql/0001_create_record.sql');
        self::assertFileExists($root . '/migrations/mysql/0001_create_record.down.sql');
        self::assertFileExists($root . '/server/src/Controller/RecordController.php');
        self::assertFileExists($root . '/web/pages/RecordPage.tsx');
        self::assertFileExists($root . '/server/tests/Integration/RecordRepositoryTest.php');
        self::assertFileExists($root . '/phpunit.xml.dist');
        self::assertFileExists($root . '/vitest.config.ts');
        self::assertFileExists($root . '/test-support/setup.ts');

        $manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true);
        if (!is_array($manifest)) {
            self::fail('manifest.json 必须是对象');
        }
        self::assertSame('sand-oa', $manifest['app']);
        self::assertSame(['mysql', 'pgsql'], $manifest['databases']);
        self::assertSame('MIT', $manifest['license']);
    }

    public function testRejectsNonEmptyDirectory(): void
    {
        $root = $this->makePlugin();
        $this->expectException(\RuntimeException::class);
        (new PluginScaffolder())->create($root, PluginDefinition::make('sand-oa', '办公自动化'));
    }

    public function testRejectsUnsafeTitle(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PluginDefinition::make('sand-oa', '办公"自动化');
    }

    public function testEscapesYamlAndJsonTitle(): void
    {
        $templates = (new PluginScaffolder())->buildTemplates(PluginDefinition::make('sand-oa', '办公: 自动化 # 一号'));

        self::assertStringContainsString('title: "办公: 自动化 # 一号"', $templates['contract/openapi.yaml']);
        $manifest = json_decode($templates['manifest.json'], true);
        self::assertIsArray($manifest);
        $menus = $manifest['menus'] ?? null;
        self::assertIsArray($menus);
        $menu = $menus[0] ?? null;
        self::assertIsArray($menu);
        self::assertSame('办公: 自动化 # 一号', $menu['title']);
    }

    public function testBuildsHyphenatedPluralResourcePath(): void
    {
        $leave = PluginDefinition::make('sand-oa', '办公自动化', 'leave_request');
        self::assertSame('leave-requests', $leave->resourcePlural);
        self::assertSame('sand_oa_leave_request', $leave->table);

        $address = PluginDefinition::make('sand-oa', '办公自动化', 'address');
        self::assertSame('addresses', $address->resourcePlural);
    }

    public function testRejectsTableNameWhenIndexWouldExceedLimit(): void
    {
        PluginDefinition::make('sand-oa', '办公自动化', str_repeat('a', 45));

        $this->expectException(\InvalidArgumentException::class);
        PluginDefinition::make('sand-oa', '办公自动化', str_repeat('a', 46));
    }

    private function makePlugin(): string
    {
        $root = $this->makeTestDir();
        $plugin = PluginDefinition::make('sand-oa', '办公自动化');
        (new PluginScaffolder())->create($root, $plugin);

        return $root;
    }

    private function makeTestDir(): string
    {
        $root = sys_get_temp_dir() . '/sand-plugin-scaffold-' . getmypid() . '-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0700) && !is_dir($root)) {
            self::fail('无法创建测试临时目录');
        }
        $this->testDirs[] = $root;

        return $root;
    }

    private function removeTree(string $root): void
    {
        $prefix = sys_get_temp_dir() . '/sand-plugin-scaffold-';
        if (!str_starts_with($root, $prefix)) {
            self::fail('拒绝清理测试临时目录之外的路径');
        }
        if (is_link($root) || is_file($root)) {
            unlink($root);
            return;
        }
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($root);
    }
}
