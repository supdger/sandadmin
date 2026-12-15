<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 会话或机器令牌认证器的权限版本装饰器；不保存任何请求态。 */
final readonly class VersionedAuthenticator implements Authenticator
{
    public function __construct(
        private Authenticator $inner,
        private AuthzVersionValidator $versions,
    ) {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $user = $this->inner->authenticate($token);
        $this->versions->assertCurrent($user);

        return $user;
    }
}
