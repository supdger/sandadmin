<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Exception\ConnectionException;

/** 数据库连接类故障识别：约束、语法、权限错误不按依赖中断处理。 */
final class DatabaseFailure
{
    public static function isConnectionFailure(\Throwable $error): bool
    {
        for ($current = $error; $current instanceof \Throwable; $current = $current->getPrevious()) {
            if ($current instanceof ConnectionException) {
                return true;
            }
            if ($current instanceof \PDOException && PdoError::isConnectionFailure($current)) {
                return true;
            }
            $message = strtolower($current->getMessage());
            if (str_contains($message, '数据库连接建立失败')
                || str_contains($message, '数据库连接未建立')
                || str_contains($message, 'connection refused')
                || str_contains($message, 'could not connect to server')
                || str_contains($message, 'no connection to the server')) {
                return true;
            }
        }

        return false;
    }

    private function __construct()
    {
    }
}
