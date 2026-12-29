<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

/** 角色事务内部重试信号；只在持锁后发现持有人名单变长时使用。 */
final class RoleHolderSetChanged extends \RuntimeException
{
}
