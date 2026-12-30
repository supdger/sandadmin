<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\SessionAuthenticator;

/** 身份解析链的唯一装配口：生产会话优先，开发构建再追加回环开发令牌。 */
final class PrincipalFactory
{
    /**
     * @param Connection|null $strongConnection 会话与授权判定用的主库绑定连接；
     *     空则退回业务连接自身（单主部署两者本就同一会话）。会话校验、用户状态
     *     与权限码读取离开主从路由连接后，副本滞后读不到撤权前状态，
     *     只读业务请求也不再因心跳写粘滞主库，副本才能承接读流量。
     */
    public static function create(Connection $connection, ?Connection $strongConnection = null): PrincipalProvider
    {
        $authConnection = $strongConnection ?? $connection;
        $authenticator = new SessionAuthenticator($authConnection);
        $providers = [new SessionPrincipalProvider($authConnection, $authenticator)];

        // SAND-DEV-BEGIN
        if (class_exists(DevPrincipal::class)) {
            $providers[] = new DevPrincipal($connection);
        }
        // SAND-DEV-END

        return new CompositePrincipalProvider($providers);
    }
}
