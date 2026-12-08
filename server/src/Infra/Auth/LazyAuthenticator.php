<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;

/**
 * 首次真实验票时才建立数据库认证器。中间件实例随 worker 常驻，
 * 未登录短路、公开路由与探活请求因此不提前占用数据库连接。
 */
final class LazyAuthenticator implements Authenticator
{
    /** @var \Closure(): Authenticator */
    private readonly \Closure $factory;

    private ?Authenticator $inner = null;

    /** @param \Closure(): Authenticator $factory */
    public function __construct(\Closure $factory)
    {
        $this->factory = $factory;
    }

    public function authenticate(string $credential): AuthenticatedUser
    {
        $inner = $this->inner ??= ($this->factory)();

        return $inner->authenticate($credential);
    }
}
