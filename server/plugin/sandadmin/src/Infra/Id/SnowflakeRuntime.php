<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 受租约约束发号器的进程级唯一持有点。每个 worker 只允许挂载一次；
 * PID 变化说明连接与许可可能被 fork 继承，必须拒绝继续使用。
 */
final class SnowflakeRuntime
{
    private static ?LeasedSnowflake $generator = null;

    private function __construct()
    {
    }

    /** @throws SnowflakeUnavailableException 重复挂载或许可属于其他进程 */
    public static function mount(LeasedSnowflake $generator): void
    {
        if (self::$generator instanceof LeasedSnowflake) {
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::DuplicateMount,
                '发号器已挂载，同一进程禁止第二实例',
            );
        }
        $pid = getmypid();
        if (!is_int($pid) || $generator->ownerPid !== $pid) {
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::ProcessChanged,
                '发号许可属于其他进程，禁止 fork 后继承使用',
            );
        }
        self::$generator = $generator;
    }

    /** 未挂载即拒用：独立命令和只读维护入口不得自动申请节点。 */
    public static function generator(): LeasedSnowflake
    {
        if (!self::$generator instanceof LeasedSnowflake) {
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::NotMounted,
                '发号器未挂载，当前进程没有合法租约',
            );
        }
        $pid = getmypid();
        if (!is_int($pid) || self::$generator->ownerPid !== $pid) {
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::ProcessChanged,
                '发号许可属于其他进程，禁止 fork 后继承使用',
            );
        }

        return self::$generator;
    }

    public static function next(): int
    {
        return self::generator()->next();
    }

    public static function isReady(): bool
    {
        $generator = self::$generator;
        if (!$generator instanceof LeasedSnowflake) {
            return false;
        }
        $pid = getmypid();

        return is_int($pid) && $generator->ownerPid === $pid && $generator->isReady();
    }

    public static function hasGenerator(): bool
    {
        return self::$generator instanceof LeasedSnowflake;
    }

    /** 存量编号策略由发号许可实例非静态持有，随许可生命周期一起消灭。 */
    public static function mountLegacyIdPolicy(LegacyIdPolicy $policy): void
    {
        self::generator()->mountLegacyIdPolicy($policy);
    }

    public static function legacyIdPolicy(): ?LegacyIdPolicy
    {
        return self::$generator?->legacyIdPolicy();
    }

    public static function clearLegacyPolicy(): void
    {
        self::$generator?->clearLegacyPolicy();
    }

    /** 正常退出先本地停发；条件释放由启动装配的退出回调继续执行。 */
    public static function stop(): void
    {
        self::$generator?->stop();
    }

    /** 仅测试隔离使用：先停发再清理进程级引用，生产运行期不得调用。 */
    public static function reset(): void
    {
        self::stop();
        self::$generator = null;
    }
}
