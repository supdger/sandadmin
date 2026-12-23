<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Closure;
use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\DatabaseControl;

/**
 * 多实例首次初始化唯一执行者协调器：
 * 利用目标库会话级互斥锁保证多容器启动时只有一个实例执行初始化。
 */
final class SetupCoordinator
{
    public const PG_LOCK_KEY = 4815162342;
    public const MYSQL_LOCK_NAME = 'sandadmin_host_setup_init';

    /** 非阻塞申请跨实例初始化互斥锁；已有其他实例正在初始化时返回 false。 */
    public static function tryAcquire(PDO $pdo): bool
    {
        $driver = self::driverOf($pdo);
        if ($driver === 'pgsql') {
            $statement = $pdo->prepare('SELECT pg_try_advisory_lock(:key)');
            if (!$statement instanceof \PDOStatement) {
                throw new \RuntimeException(ErrorText::detail('setup_db_connection_failed'));
            }
            $statement->execute(['key' => self::PG_LOCK_KEY]);
            $locked = $statement->fetchColumn();

            return in_array($locked, [true, 't', '1', 1], true);
        }
        if ($driver === 'mysql') {
            $statement = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
            if (!$statement instanceof \PDOStatement) {
                throw new \RuntimeException(ErrorText::detail('setup_db_connection_failed'));
            }
            $statement->execute(['name' => self::MYSQL_LOCK_NAME]);
            $locked = $statement->fetchColumn();
            if ($locked === null || $locked === false) {
                throw new \RuntimeException(ErrorText::detail('setup_db_connection_failed'));
            }

            return in_array($locked, [1, '1'], true);
        }

        throw new \RuntimeException(ErrorText::detail('setup_env_db_type_invalid'));
    }

    /** 本会话仍持有初始化锁才返回 true；会话断开或查询失败一律按已失锁处理。 */
    public static function isHeld(PDO $pdo): bool
    {
        try {
            if (self::driverOf($pdo) === 'mysql') {
                $statement = $pdo->prepare('SELECT IS_USED_LOCK(:name) = CONNECTION_ID()');
                $params = ['name' => self::MYSQL_LOCK_NAME];
            } else {
                // pg_locks 把 bigint 键拆成高低两个 32 位。
                $statement = $pdo->prepare(
                    "SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted AND classid = :high AND objid = :low AND objsubid = 1",
                );
                $params = ['high' => intdiv(self::PG_LOCK_KEY, 4294967296), 'low' => self::PG_LOCK_KEY % 4294967296];
            }
            if (!$statement instanceof \PDOStatement || !$statement->execute($params)) {
                return false;
            }

            return in_array($statement->fetchColumn(), [1, '1'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function assertHeld(PDO $pdo): void
    {
        if (!self::isHeld($pdo)) {
            throw new SetupException(
                ErrorText::detail('setup_state_uncertain'),
                ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE,
                503,
            );
        }
    }

    public static function release(PDO $pdo): void
    {
        $driver = self::driverOf($pdo);
        if ($driver === 'pgsql') {
            $statement = $pdo->prepare('SELECT pg_advisory_unlock(:key)');
            if ($statement instanceof \PDOStatement) {
                $statement->execute(['key' => self::PG_LOCK_KEY]);
            }

            return;
        }
        if ($driver === 'mysql') {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            if ($statement instanceof \PDOStatement) {
                $statement->execute(['name' => self::MYSQL_LOCK_NAME]);
            }
        }
    }

    /**
     * 目标库初始化状态探测：任一未软删超管或完成记录存在即已安装；
     * 空库缺表按未安装，连接/权限等不确定错误返回 null，调用方必须 fail-closed。
     */
    public static function installationCompleted(PDO $pdo): ?bool
    {
        $uncertain = false;
        foreach ([
            'SELECT COUNT(*) FROM sand_system_user WHERE is_super AND delete_time IS NULL',
            "SELECT COUNT(*) FROM sand_system_installation WHERE id = 1 AND setup_state = 'completed'",
        ] as $sql) {
            try {
                $statement = DatabaseControl::query($pdo, $sql);
                $count = $statement === false ? 0 : $statement->fetchColumn();
                if (is_numeric($count) && (int) $count > 0) {
                    return true;
                }
            } catch (\Throwable $error) {
                if (self::isMissingTableError($error)) {
                    continue;
                }
                $uncertain = true;
            }
        }

        return $uncertain ? null : false;
    }

    private static function isMissingTableError(\Throwable $error): bool
    {
        $message = strtolower($error->getMessage());
        if ($error instanceof \PDOException) {
            $sqlState = $error->errorInfo[0] ?? null;
            if (is_string($sqlState) && in_array(strtolower($sqlState), ['42p01', '42s02'], true)) {
                return true;
            }
        }

        return str_contains($message, 'no such table')
            || str_contains($message, 'undefined table')
            || (str_contains($message, 'relation') && str_contains($message, 'does not exist'))
            || (str_contains($message, 'table') && str_contains($message, "doesn't exist"));
    }

    /**
     * 在跨实例初始化锁保护下执行回调；抢锁失败返回 409 SETUP_IN_PROGRESS。
     *
     * @template T
     * @param Closure(): T $action
     * @return T
     */
    public static function runExclusive(PDO $pdo, Closure $action): mixed
    {
        if (!self::tryAcquire($pdo)) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_IN_PROGRESS),
                ErrorCodeRegistry::SETUP_IN_PROGRESS,
                409,
            );
        }
        try {
            return $action->__invoke();
        } finally {
            try {
                self::release($pdo);
            } catch (\Throwable) {
                // 会话关闭时数据库也会自动释放会话级锁，这里不覆盖业务异常。
            }
        }
    }

    private static function driverOf(PDO $pdo): string
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? strtolower($driver) : '';
    }
}
