<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\PDO\Exception;

/** PDO 异常分类：只把连接类故障标成可重建连接，约束/语法错误不误判重连。 */
final class PdoError
{
    /** 记录连接故障并转换成 DBAL 驱动异常；异常消息不追加 DSN 或凭据。 */
    public static function note(ProcessDatabase $database, \PDOException $error): Exception
    {
        $database->noteException($error);

        return Exception::new($error);
    }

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

    /** 主备切换导致原主库降级只读时的错误识别，供写连接触发重建路由。 */
    public static function isReadOnlyFailover(\PDOException $error): bool
    {
        if (self::sqlState($error) === '25006') {
            return true;
        }
        $info = $error->errorInfo;
        if (is_array($info)) {
            $code = $info[1] ?? null;
            if (is_string($code) && preg_match('/^\d+$/', $code) === 1) {
                $code = (int) $code;
            }
            if (is_int($code) && in_array($code, [1290, 1836], true)) {
                return true;
            }
        }
        $message = strtolower($error->getMessage());

        return str_contains($message, 'read-only transaction')
            || str_contains($message, 'super_read_only')
            || str_contains($message, 'running with the --read-only option');
    }

    /** MySQL 连接故障常报 HY000，需要按错误信息的驱动错误码再分类。 */
    private static function isMysqlConnectionError(\PDOException $error): bool
    {
        $info = $error->errorInfo;
        if (!is_array($info)) {
            return false;
        }
        $driverCode = $info[1] ?? null;
        if (is_string($driverCode) && preg_match('/^\d+$/', $driverCode) === 1) {
            $driverCode = (int) $driverCode;
        }

        return is_int($driverCode) && in_array($driverCode, [2002, 2003, 2006, 2013, 2055], true);
    }

    private static function sqlState(\PDOException $error): string
    {
        $info = $error->errorInfo;
        if (is_array($info) && isset($info[0]) && is_string($info[0])) {
            return strtoupper($info[0]);
        }
        $code = $error->getCode();

        return is_string($code) ? strtoupper($code) : '';
    }
}
