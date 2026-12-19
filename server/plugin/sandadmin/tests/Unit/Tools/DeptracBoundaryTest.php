<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/** deptrac 插件边界回归：生成静态桥可调用 sample 插件，宿主其他类仍禁止反向依赖。 */
final class DeptracBoundaryTest extends TestCase
{
    private string $fixtureRoot = '';

    protected function tearDown(): void
    {
        if ($this->fixtureRoot !== '' && is_dir($this->fixtureRoot)) {
            self::removeTree($this->fixtureRoot);
            $this->fixtureRoot = '';
        }
    }

    public function testGeneratedBridgeMayInvokeSamplePluginButKernelMayNotDependOnIt(): void
    {
        $root = $this->makeFixture();

        [$passStatus, $passOutput] = $this->analyse($root);
        self::assertSame(0, $passStatus, $passOutput);

        file_put_contents($root . '/plugin/sandadmin/src/Http/BadReverseDependency.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Sandadmin\Http;

            use plugin\sample\app\controller\NoteController;

            final class BadReverseDependency
            {
                public function bad(): ?NoteController
                {
                    return null;
                }
            }
            PHP);

        [$failStatus, $failOutput] = $this->analyse($root);
        self::assertSame(1, $failStatus, $failOutput);
        self::assertStringContainsString('BadReverseDependency', $failOutput);
        self::assertStringContainsString('must not depend on plugin\sample\app\controller\NoteController', $failOutput);
    }

    private function makeFixture(): string
    {
        $root = sys_get_temp_dir() . '/deptrac-boundary-' . getmypid() . '-' . bin2hex(random_bytes(4));
        foreach ([
            'plugin/sandadmin/src/Contract/Generated',
            'plugin/sandadmin/src/Http',
            'plugin/sandadmin/app',
            'plugin/sand-sample/app/controller',
        ] as $dir) {
            if (!mkdir($root . '/' . $dir, 0755, true) && !is_dir($root . '/' . $dir)) {
                self::fail('无法创建临时 deptrac 目录');
            }
        }
        $config = dirname(__DIR__, 6) . '/server/plugin/sandadmin/deptrac.yaml';
        if (!copy($config, $root . '/plugin/sandadmin/deptrac.yaml')) {
            self::fail('无法复制 deptrac 配置');
        }
        file_put_contents($root . '/plugin/sand-sample/app/controller/NoteController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace plugin\sample\app\controller;

            final class NoteController
            {
            }
            PHP);
        file_put_contents($root . '/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Sandadmin\Contract\Generated;

            use plugin\sample\app\controller\NoteController;

            final class PluginHttpInvoker
            {
                public function invoke(): NoteController
                {
                    return new NoteController();
                }
            }
            PHP);
        $this->fixtureRoot = $root;

        return $root;
    }

    /** @return array{0: int, 1: string} */
    private function analyse(string $root): array
    {
        $deptrac = dirname(__DIR__, 6) . '/server/vendor/bin/deptrac';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($deptrac)
            . ' analyse --config-file=' . escapeshellarg($root . '/plugin/sandadmin/deptrac.yaml')
            . ' --no-cache 2>&1';
        $lines = [];
        $status = 0;
        exec($command, $lines, $status);

        return [$status, implode("\n", $lines)];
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
}
