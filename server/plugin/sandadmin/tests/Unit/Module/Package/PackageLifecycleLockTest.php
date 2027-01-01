<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageLifecycleLock;
use Sandadmin\Tests\Support\FileKit;

/** 生命周期锁的目录解析：目标锁落在插件根旁边，work-dir 锁落在登记根。 */
final class PackageLifecycleLockTest extends TestCase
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

    /** 回归：首次安装用 --plugin-dir 指向尚未建立的多层路径时，锁不得先于
     * 安装自己的递归建目录失败；装/升/卸本就负责建这个目录。 */
    public function testAcquireCreatesMissingMultilevelPluginDir(): void
    {
        $pluginDir = $this->dir . '/a/b/c/plugins';
        $workDir = $this->dir . '/work';
        mkdir($workDir, 0755, true);

        $lock = PackageLifecycleLock::acquire($workDir, $pluginDir);

        self::assertDirectoryExists($pluginDir);
        self::assertFileExists($this->dir . '/a/b/c/.plugins.lifecycle.lock');
        $lock->release();
    }
}
