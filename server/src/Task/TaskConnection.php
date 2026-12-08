<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Runtime\DatabaseStartupCheck;

/**
 * CLI 场景的临时连接入口：从数据库配置数组构造 PDO。
 *
 * TODO(B2): 统一数据库连接入口落地后，本类应删除，CLI 与 webman
 * 进程共用同一连接工厂；当前仅为过渡接缝，不引入第二套连接管理。
 */
final class TaskConnection
{
    /**
     * @param array<array-key, mixed> $databaseConfig config('database.connections.pgsql') 形状
     */
    public static function pdo(array $databaseConfig): \PDO
    {
        try {
            return DatabaseStartupCheck::connect($databaseConfig);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new TaskStorageException($exception->getMessage(), 0, $exception);
        }
    }
}
