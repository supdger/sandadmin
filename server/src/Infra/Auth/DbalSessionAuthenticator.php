<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;

/**
 * sand_system_session 的权限版本认证入口。实现与 DatabaseSessionAuthenticator
 * 同源：返回签发时持久化的 credential_version，是否过期由外层版本校验收口。
 */
final readonly class DbalSessionAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        return (new DatabaseSessionAuthenticator($this->connection))->authenticate($token);
    }
}
