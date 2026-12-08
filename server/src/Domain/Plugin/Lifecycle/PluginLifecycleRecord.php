<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 生命周期账本的一行。rollback* 只在 upgrading 暂态有值：进程在升级
 * 中途失败后，恢复路径仍能知道应回到哪个稳定态与版本。
 */
final readonly class PluginLifecycleRecord
{
    public function __construct(
        public string $orgKey,
        public string $app,
        public PluginLifecycleState $state,
        public ?string $version,
        public ?string $targetVersion = null,
        public ?PluginLifecycleState $rollbackState = null,
        public ?string $rollbackVersion = null,
    ) {
    }

    public static function uninstalled(string $orgKey, string $app): self
    {
        return new self($orgKey, $app, PluginLifecycleState::Uninstalled, null);
    }
}
