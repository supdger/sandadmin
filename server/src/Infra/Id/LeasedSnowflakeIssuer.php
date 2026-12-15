<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Domain\Id\SnowflakeIssuer;

/** 生产雪花发号口：只允许当前进程已挂载的租约发号器出号。 */
final class LeasedSnowflakeIssuer implements SnowflakeIssuer
{
    public function next(): int
    {
        return SnowflakeRuntime::next();
    }
}
