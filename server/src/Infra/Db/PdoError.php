<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** PDO 异常分类：只把连接类故障标成可重建连接，约束/语法错误不误判重连。 */
final class PdoError
{
    public static function isConnectionFailure(\PDOException $error): bool
    {
        $state = self::sqlState($error);
        if ($state !== '' && (str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true))) {
            return true;
        }
        if (self::isMysqlConnectionError($error)) {
            return true;
        }
        $message = strtolower($error->getMessage());

        return str_contains($message, 'server closed the connection')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'connection reset')
            || str_contains($message, 'terminating connection')
            || str_contains($message, 'no connection to the server')
            || str_contains($message, 'could not connect to server')
            || str_contains($message, 'gone away')
            || str_contains($message, 'lost connection');
    }

    /** MySQL 连接故障常报 HY000，需要按错误信息的驱动错误码再分类。 */
    private static function isMysqlConnectionError(\PDOException $error): bool
    {
        $driverCode = self::driverCode($error);

        return is_int($driverCode) && in_array($driverCode, [2002, 2003, 2006, 2013, 2055], true);
    }

    /** 明确只读拒写；MySQL 1290 必须由调用侧结合角色探测复核后才按只读处理。 */
    public static function isReadOnlyFailure(\PDOException $error): bool
    {
        $state = self::sqlState($error);
        if ($state === '25006') {
            return true;
        }
        $driverCode = self::driverCode($error);

        return $driverCode === 1792;
    }

    /** MySQL 1290 只是候选信号，必须由当前角色探针确认，不能直接当地理拓扑结论。 */
    public static function isMysqlReadOnlyCandidate(\PDOException $error): bool
    {
        return self::driverCode($error) === 1290;
    }

    /** 事务冲突、锁等待或语句超时；保留细目但不自动重放事务。 */
    public static function isConflictOrTimeout(\PDOException $error): bool
    {
        $state = self::sqlState($error);
        if (in_array($state, ['40001', '40P01', '55P03', '57014'], true)) {
            return true;
        }
        $driverCode = self::driverCode($error);

        return is_int($driverCode) && in_array($driverCode, [1205, 1213, 3024], true);
    }

    public static function driverCode(\PDOException $error): ?int
    {
        $info = $error->errorInfo;
        if (!is_array($info)) {
            return null;
        }
        $driverCode = $info[1] ?? null;
        if (is_string($driverCode) && preg_match('/^\d+$/', $driverCode) === 1) {
            return (int) $driverCode;
        }

        return is_int($driverCode) ? $driverCode : null;
    }

    public static function sqlState(\PDOException $error): string
    {
        $info = $error->errorInfo;
        if (is_array($info) && isset($info[0]) && is_string($info[0])) {
            return strtoupper($info[0]);
        }
        $code = $error->getCode();

        return is_string($code) ? strtoupper($code) : '';
    }
}
