<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Stream;

/**
 * 流式会话的插件运行状态复核探针（开流 0 延迟准入 + 运行期 <=5 秒周期复核）。
 * 探针异常或返回 null 一律按停用处理（fail-closed）。
 */
interface StreamPluginProbe
{
    public function isExecutable(string $pluginCode): bool;

    public function stateVersion(string $pluginCode): ?int;
}
