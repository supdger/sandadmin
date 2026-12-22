<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Dotenv\Dotenv;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\AssemblyIntegrityGuard;
use support\App;

/**
 * 主进程启动入口：在 Webman 执行任何配置文件之前完成内核落位与装配代次校验。
 *
 * 装配启用时配置只从已校验快照装载；未启用时行为与 support\App 相同。
 */
final class KernelApp extends App
{
    public static function run(): void
    {
        // 与框架同一方式预读 .env：插件目录等环境项参与装配校验，不能等框架自己加载。
        if (is_file(run_path('.env'))) {
            Dotenv::createUnsafeImmutable(run_path())->load();
        }
        self::mount(base_path(), ['route', 'container']);
        parent::run();
    }

    /** @param list<string> $excludes */
    public static function loadAllConfig(array $excludes = []): void
    {
        if (!self::mount(base_path(), $excludes)) {
            parent::loadAllConfig($excludes);
        }
    }

    /**
     * 校验并装载装配快照；装配未启用时返回 false，由调用方走普通配置加载。
     *
     * @param list<string> $excludes
     */
    public static function mount(string $hostRoot, array $excludes = []): bool
    {
        if (AssemblyConfig::snapshot() !== null) {
            return true;
        }
        $snapshot = AssemblyIntegrityGuard::verify(KernelLocationGuard::assert($hostRoot));
        if ($snapshot === null) {
            return false;
        }
        AssemblyConfig::mount($snapshot, $excludes);

        return true;
    }
}
