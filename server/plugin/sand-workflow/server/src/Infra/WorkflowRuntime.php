<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Infra;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use SandWorkflow\Http\WorkflowHttpApi;
use SandWorkflow\Service\WorkflowEngine;

/** 从显式环境变量创建插件运行对象；不存在任何隐藏配置读取或宿主写侵入。 */
final class WorkflowRuntime
{
    public static function connectionFromEnvironment(): Connection
    {
        $driver = self::requiredEnv('SAND_WORKFLOW_DB_DRIVER');
        if ($driver === 'pgsql') {
            return DriverManager::getConnection([
                'driver' => 'pdo_pgsql',
                'host' => self::requiredEnv('SAND_WORKFLOW_PG_HOST'),
                'port' => (int) self::requiredEnv('SAND_WORKFLOW_PG_PORT'),
                'dbname' => self::requiredEnv('SAND_WORKFLOW_PG_DB'),
                'user' => self::requiredEnv('SAND_WORKFLOW_PG_USER'),
                'password' => self::requiredEnv('SAND_WORKFLOW_PG_PASSWORD'),
            ]);
        }
        if ($driver === 'mysql') {
            return DriverManager::getConnection([
                'driver' => 'pdo_mysql',
                'host' => self::requiredEnv('SAND_WORKFLOW_MYSQL_HOST'),
                'port' => (int) self::requiredEnv('SAND_WORKFLOW_MYSQL_PORT'),
                'dbname' => self::requiredEnv('SAND_WORKFLOW_MYSQL_DB'),
                'user' => self::requiredEnv('SAND_WORKFLOW_MYSQL_USER'),
                'password' => self::requiredEnv('SAND_WORKFLOW_MYSQL_PASSWORD'),
                'charset' => 'utf8mb4',
            ]);
        }

        throw new \InvalidArgumentException('SAND_WORKFLOW_DB_DRIVER 只支持 pgsql 或 mysql');
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new \RuntimeException('缺少工作流数据库配置：' . $name);
        }

        return $value;
    }

    public static function api(Connection $connection, int $nodeId = 1): WorkflowHttpApi
    {
        $store = new WorkflowStore($connection);
        $engine = new WorkflowEngine($connection, $store, new SnowflakeGenerator($nodeId), new SystemClock());

        return new WorkflowHttpApi($engine);
    }
}
