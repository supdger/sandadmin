<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Sandadmin\Domain\Ai\AiIdIssuer;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/** 生产 AI 发号口：只允许当前进程已挂载的租约发号器出号。 */
final class RuntimeAiIdIssuer implements AiIdIssuer
{
    public function next(): int
    {
        return SnowflakeRuntime::next();
    }
}
