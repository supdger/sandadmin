<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * 多 Worker 插件状态失效协调总线端口。
 * 启停事务提交后发布新状态版本，所有 Worker 在下一次请求即可感知失效，不依赖 TTL 过期。
 */
interface PluginInvalidationBusInterface
{
    /** 读取共享协调层中该插件最新状态版本；不可达或未登记返回 null（调用方回查权威库）。 */
    public function currentVersion(string $pluginCode): ?int;

    /** 读取全局最新状态版本；不可达返回 null。 */
    public function globalVersion(): ?int;

    /** 事务提交后发布插件状态失效事件并推进共享版本号。 */
    public function publishInvalidation(string $pluginCode, int $stateVersion): void;
}
