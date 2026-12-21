<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件 7 态持久生命周期状态机（N00/N01 冻结契约）。
 * 历史账本中的 installed 在读取时映射为 Enabled，新代码禁止再写入 installed。
 */
enum PluginState: string
{
    case Installing = 'installing';
    case Disabled = 'disabled';
    case Enabled = 'enabled';
    case Upgrading = 'upgrading';
    case Uninstalling = 'uninstalling';
    case Uninstalled = 'uninstalled';
    case Broken = 'broken';

    /** 从存储值还原，兼容历史 installed 状态。 */
    public static function fromStorage(string $raw): self
    {
        if ($raw === 'installed') {
            return self::Enabled;
        }

        return self::from($raw);
    }

    /** 尝试解析存储值，未知值返回 null。 */
    public static function tryFromStorage(string $raw): ?self
    {
        if ($raw === 'installed') {
            return self::Enabled;
        }

        return self::tryFrom($raw);
    }

    /** 是否已安装（含停用/升级中/卸载中，不含已卸载/安装中/损坏）。 */
    public function isInstalled(): bool
    {
        return match ($this) {
            self::Disabled, self::Enabled, self::Upgrading, self::Uninstalling => true,
            self::Installing, self::Uninstalled, self::Broken => false,
        };
    }

    /** 当前是否具备执行资格（0 延迟停用底线：仅 Enabled 可执行）。 */
    public function isExecutable(): bool
    {
        return $this === self::Enabled;
    }

    /** 是否处于中间过渡态（中断后需恢复）。 */
    public function isTransitioning(): bool
    {
        return match ($this) {
            self::Installing, self::Upgrading, self::Uninstalling => true,
            default => false,
        };
    }

    /** 严格按设计契约 3.4.4 校验合法状态迁移。 */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Installing => in_array($target, [self::Disabled, self::Broken, self::Uninstalled], true),
            self::Disabled => in_array($target, [self::Enabled, self::Upgrading, self::Uninstalling, self::Broken], true),
            self::Enabled => in_array($target, [self::Disabled, self::Upgrading, self::Broken], true),
            self::Upgrading => in_array($target, [self::Enabled, self::Disabled, self::Broken], true),
            self::Uninstalling => in_array($target, [self::Uninstalled, self::Disabled, self::Broken], true),
            self::Uninstalled => in_array($target, [self::Installing, self::Broken], true),
            self::Broken => in_array($target, [self::Disabled, self::Uninstalled], true),
        };
    }
}
