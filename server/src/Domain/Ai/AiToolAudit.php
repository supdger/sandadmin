<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 工具闸门审计写入口；实现应接内核审计链，失败不得静默吞掉。 */
interface AiToolAudit
{
    public function record(AiToolEvent $event): void;
}
