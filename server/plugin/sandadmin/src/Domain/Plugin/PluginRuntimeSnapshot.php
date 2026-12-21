<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * 插件权威运行态快照（不可变值对象）。
 * 持久状态覆盖 7 态（installing/disabled/enabled/upgrading/uninstalling/uninstalled/broken）
 * 及历史兼容态 installed；仅 enabled（与历史兼容 installed）具备执行资格。
 */
final readonly class PluginRuntimeSnapshot
{
    /** @var list<string> */
    private const EXECUTABLE_STATES = ['enabled', 'installed'];

    /** @var list<string> */
    private const INSTALLED_STATES = ['enabled', 'disabled', 'installing', 'upgrading', 'uninstalling', 'broken', 'installed'];

    public function __construct(
        public string $code,
        public string $state,
        public ?string $version,
        public int $stateVersion,
        public string $releaseId = '',
    ) {
        if ($code === '') {
            throw new \InvalidArgumentException('plugin code must not be empty');
        }
        if ($stateVersion < 0) {
            throw new \InvalidArgumentException('plugin state version must be non-negative');
        }
    }

    public function isInstalled(): bool
    {
        return $this->version !== null && in_array($this->state, self::INSTALLED_STATES, true);
    }

    public function isExecutable(): bool
    {
        return $this->version !== null && in_array($this->state, self::EXECUTABLE_STATES, true);
    }

    public function installedVersion(): ?string
    {
        return $this->isInstalled() ? $this->version : null;
    }

    public function enabledVersion(): ?string
    {
        return $this->isExecutable() ? $this->version : null;
    }
}
