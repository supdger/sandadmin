<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计时钟端口；测试用固定钟，生产用 UTC 系统钟。 */
interface AuditClockInterface
{
    public function now(): \DateTimeImmutable;
}
