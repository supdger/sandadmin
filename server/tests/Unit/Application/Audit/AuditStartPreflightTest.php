<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Audit\AuditStartPreflight;

final class AuditStartPreflightTest extends TestCase
{
    public function testInvalidAuditConfigFailsBeforeWebStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditStartPreflight::assertWebCommand(['start.php', 'start'], ['batch_size' => 0]);
    }

    public function testStopCommandRemainsUsableWithInvalidAuditConfig(): void
    {
        AuditStartPreflight::assertWebCommand(['start.php', 'stop'], ['batch_size' => 0]);
        $this->addToAssertionCount(1);
    }
}
