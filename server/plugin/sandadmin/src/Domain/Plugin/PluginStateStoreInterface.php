<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 权威插件状态源端口（由 DBAL 等持久化层实现；查询异常时向外抛出供调用方 fail-closed）。 */
interface PluginStateStoreInterface
{
    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot;

    public function globalStateVersion(): int;
}
