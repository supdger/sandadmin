<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * KernelPaths 路径覆写选项（支持只读部署挂载与单测隔离）。
 * 所有字段留空时按默认宿主目录与环境覆写变量解析。
 * assemblyEnabled 不能打开宿主已写明 enabled=false 的装配机制。
 */
final readonly class KernelPathOptions
{
    public function __construct(
        public ?string $pluginDir = null,
        public ?string $runtimeRoot = null,
        public ?string $publicRoot = null,
        public ?string $assemblyRoot = null,
        public ?string $activeReleaseId = null,
        public ?string $activeAssemblyPath = null,
        public ?bool $assemblyEnabled = null,
        public bool $readEnvironment = true,
    ) {
    }
}
