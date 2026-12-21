<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Stream;

use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Stream\StreamPluginProbe;

/** 桥接宿主 PluginRuntimeStatusInterface 到流式会话插件复核探针（异常一律 fail-closed）。 */
final readonly class RuntimeStreamProbe implements StreamPluginProbe
{
    public function __construct(private PluginRuntimeStatusInterface $runtimeStatus)
    {
    }

    public function isExecutable(string $pluginCode): bool
    {
        try {
            return $this->runtimeStatus->isExecutable($pluginCode);
        } catch (\Throwable) {
            return false;
        }
    }

    public function stateVersion(string $pluginCode): ?int
    {
        try {
            if (!$this->runtimeStatus->isExecutable($pluginCode)) {
                return null;
            }

            return $this->runtimeStatus->stateVersion($pluginCode);
        } catch (\Throwable) {
            return null;
        }
    }
}
