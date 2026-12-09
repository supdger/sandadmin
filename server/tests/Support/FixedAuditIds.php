<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Audit\AuditIdGeneratorInterface;

final class FixedAuditIds implements AuditIdGeneratorInterface
{
    private int $next = 100000000000000001;

    public function nextId(): string
    {
        return (string) $this->next++;
    }
}
