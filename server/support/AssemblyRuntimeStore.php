<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace support;

use Sandadmin\Contract\AssemblyRuntime;

/**
 * 宿主进程接线层持有的装配快照引用。业务内核只保存不可变对象；
 * 这个引用本身属于 Worker 启动期挂载一次的进程资源，换代次必须重载 Worker。
 */
final class AssemblyRuntimeStore
{
    private static ?AssemblyRuntime $current = null;

    private function __construct()
    {
    }

    public static function mount(AssemblyRuntime $runtime): void
    {
        if (self::$current !== null && self::$current->releaseId() !== $runtime->releaseId()) {
            throw new \RuntimeException('ASSEMBLY_MISMATCH: 同一 Worker 不允许不重载就切换装配代次');
        }
        self::$current = $runtime;
    }

    public static function current(): ?AssemblyRuntime
    {
        return self::$current;
    }

    /** 测试进程显式清理；生产 Worker 不调用，换代次靠进程重载。 */
    public static function resetForTest(): void
    {
        self::$current = null;
    }
}
