<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelPackageAdapterInterface;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;
use Webman\Bootstrap;

/**
 * 内核落位与双模互斥启动守卫（P0-16 / N04 / D04）。
 *
 * 在主进程加载配置（server/config/process.php）与 Worker 启动（server/support/bootstrap.php）
 * 之前执行预检：
 * - 禁止 server/plugin/sandadmin/src/ 与 server/vendor/ 双份内核并存；
 * - 缺失内核或目录结构残缺时 fail-closed 拒启；
 * - 发现 D04 违规 vendor 来源（软链、path 仓、本地 artifact 仓）时 fail-closed 拒启；
 * - 不自动删除文件、不按加载顺序静默选择。
 */
final class KernelLocationGuard implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        self::assert(base_path());
    }

    /**
     * 校验并返回解析后的 KernelPaths；异常时先向 STDERR 打印明确诊断再抛出（fail-closed）。
     */
    public static function assert(
        string $hostRoot,
        ?KernelPackageAdapterInterface $packageAdapter = null,
        ?KernelPathOptions $options = null,
    ): KernelPaths {
        try {
            return KernelPaths::fromHostRoot($hostRoot, $packageAdapter, $options);
        } catch (KernelLocationException $error) {
            Stderr::write('[kernel-location] ' . $error->getMessage() . PHP_EOL);
            throw $error;
        }
    }
}
