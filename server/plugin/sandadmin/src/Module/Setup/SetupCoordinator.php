<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Closure;
use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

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
            $statement->execute(['key' => self::PG_LOCK_KEY]);
            $locked = $statement->fetchColumn();

            return in_array($locked, [true, 't', '1', 1], true);
        }
        if ($driver === 'mysql') {
            $statement = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
            $statement->execute(['name' => self::MYSQL_LOCK_NAME]);
            $locked = $statement->fetchColumn();

            return in_array($locked, [1, '1'], true);
        }

        throw new \RuntimeException(ErrorText::detail('setup_env_db_type_invalid'));
    }

    public static function release(PDO $pdo): void
    {
        $driver = self::driverOf($pdo);
        if ($driver === 'pgsql') {
            $statement = $pdo->prepare('SELECT pg_advisory_unlock(:key)');
            $statement->execute(['key' => self::PG_LOCK_KEY]);

            return;
        }
        if ($driver === 'mysql') {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $statement->execute(['name' => self::MYSQL_LOCK_NAME]);
        }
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
