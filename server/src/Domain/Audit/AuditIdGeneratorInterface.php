<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计事件发号端口；生产实现必须是雪花 64 位，接口输出字符串。 */
interface AuditIdGeneratorInterface
{
    /** @return numeric-string */
    public function nextId(): string;
}
