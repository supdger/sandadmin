<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/** 每次取号都回到进程级租约发号器；未挂载或许可失效时按发号器异常 fail-closed。 */
final class SnowflakeIdSource implements AiIdSource
{
    public function next(): int
    {
        return SnowflakeRuntime::next();
    }
}
