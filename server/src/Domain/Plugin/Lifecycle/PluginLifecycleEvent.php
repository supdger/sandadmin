<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 生命周期钩子收到的不可变事件；orgKey 是组织隔离边界。 */
final readonly class PluginLifecycleEvent
{
    public function __construct(
        public string $orgKey,
        public string $app,
        public PluginLifecycleAction $action,
        public PluginLifecyclePhase $phase,
        public PluginLifecycleState $fromState,
        public PluginLifecycleState $toState,
        public ?string $version,
        public ?string $targetVersion,
    ) {
    }
}
