<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Domain\Audit\AuditClockInterface;

/** 生产审计钟：统一 UTC，避免双库 datetime 精度与时区口径分叉。 */
final class SystemAuditClock implements AuditClockInterface
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
