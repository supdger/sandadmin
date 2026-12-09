<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Sandadmin\Domain\Auth\AuthzRefreshTrigger;

/** 直读主库时没有旁路权限快照可重算；保持幂等空实现，拒绝仍由版本比对完成。 */
final class DirectAuthzTrigger implements AuthzRefreshTrigger
{
    public function refresh(string $userId): void
    {
    }
}
