<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** Token 与成本计量记账端口；生产实现必须落共享存储，不能依赖进程内存。 */
interface AiUsageRecorder
{
    public function record(AiUsageRecord $record): void;
}
