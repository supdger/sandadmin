<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 旧版本被拦截后触发权限快照重算；实现必须幂等，失败不得让旧会话复活。 */
interface AuthzVersionRefreshTrigger
{
    public function refresh(string $userId): void;
}
