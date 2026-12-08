<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 权限版本权威读取口。返回 null 表示主体不存在或已不可用，调用方必须拒绝。 */
interface AuthzVersionReader
{
    public function currentVersion(string $userId): ?int;
}
