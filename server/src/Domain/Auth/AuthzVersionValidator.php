<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

use Sandadmin\Domain\Exception\SessionExpiredException;

/**
 * 会话/机器令牌携带的权限版本与权威版本一致才放行。
 * 版本缺失、变旧或异常偏大（例如恢复备份造成的回退）都按过期处理；
 * 拦截时先触发幂等重算，再拒绝本次凭证。
 */
final readonly class AuthzVersionValidator
{
    public function __construct(
        private AuthzVersionReader $reader,
        private AuthzVersionRefreshTrigger $refreshTrigger,
    ) {
    }

    /** @throws SessionExpiredException 权限版本不是当前权威版本 */
    public function assertCurrent(AuthenticatedUser $user): void
    {
        $current = $this->reader->currentVersion($user->id);
        if ($current !== null && $current === $user->authzVersion) {
            return;
        }
        $this->refreshTrigger->refresh($user->id);

        throw new SessionExpiredException('权限刚刚调整过，请重新登录');
    }
}
