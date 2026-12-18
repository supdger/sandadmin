<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;

/** 身份解析链的唯一装配口：生产会话优先，开发构建再追加回环开发令牌。 */
final class PrincipalFactory
{
    public static function create(Connection $connection): PrincipalProvider
    {
        $providers = [new SessionPrincipalProvider($connection)];

        // SAND-DEV-BEGIN
        if (class_exists(DevPrincipal::class)) {
            $providers[] = new DevPrincipal($connection);
        }
        // SAND-DEV-END

        return new CompositePrincipalProvider($providers);
    }
}
