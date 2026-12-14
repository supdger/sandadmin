<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sandadmin\PluginScaffold\PluginChecker;
use Sandadmin\PluginScaffold\PluginDefinition;
use Sandadmin\PluginScaffold\PluginScaffolder;

final class PluginScaffolderTest extends TestCase
{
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

    private function makePlugin(): string
    {
        $root = sys_get_temp_dir() . '/sand-plugin-scaffold-test';
        $this->removeTree($root);
        $plugin = PluginDefinition::make('sand-oa', '办公自动化');
        (new PluginScaffolder())->create($root, $plugin);

        return $root;
    }

    private function removeTree(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($root);
    }
}
