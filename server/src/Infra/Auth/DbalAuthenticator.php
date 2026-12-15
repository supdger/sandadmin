<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;

/**
 * sand_system_session 的真实认证入口。保留原类名作为容器装配接缝；
 * 会话版本、编号、密码过期刷新与 DatabaseSessionAuthenticator 同一份实现。
 */
final readonly class DbalAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        return (new DatabaseSessionAuthenticator($this->connection))->authenticate($token);
    }
}
