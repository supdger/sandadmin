<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Ai\SnowflakeIdSource;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Ai\AiModuleFactory;
use Sandadmin\Task\SystemClock;

/** 插件 SDK 连接通道落地前的过渡装配口；只解析宿主同一套登记连接，不读取环境或自建 PDO。 */
final class LvxuRuntime
{
    private function __construct()
    {
    }

    public static function connection(): Connection
    {
        $registry = ConnectionRegistry::fromWebman();
        if (!$registry instanceof ConnectionRegistry) {
            throw new \RuntimeException('lvxu database unavailable');
        }

        return $registry->host();
    }

    public static function cases(): CaseStore
    {
        return new CaseStore(self::connection(), new SnowflakeIdSource(), new SystemClock());
    }

    public static function ai(): AiModuleFactory
    {
        return AiModuleFactory::fromConnection(self::connection());
    }
}
