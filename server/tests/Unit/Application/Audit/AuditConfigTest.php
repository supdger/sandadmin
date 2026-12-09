<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Audit\AuditConfig;

final class AuditConfigTest extends TestCase
{
    public function testDefaultsAreSafe(): void
    {
        $config = AuditConfig::fromArray([]);

        self::assertTrue($config->enabled);
        self::assertSame(100, $config->batchSize);
        self::assertSame(1000, $config->maxBuffered);
        self::assertSame(4194304, $config->maxBufferedBytes);
        self::assertSame(1.0, $config->flushSeconds);
        self::assertSame(8.0, $config->shutdownReportSeconds);
    }

    public function testRejectsBufferSmallerThanBatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['batch_size' => 100, 'max_buffered' => 99]);
    }

    public function testRejectsNonPositiveFlushInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['flush_seconds' => 0]);
    }

    public function testRejectsTooSmallByteLimitAndInvertedDrainWindow(): void
    {
        try {
            AuditConfig::fromArray(['max_buffered_bytes' => 1024]);
            self::fail('过小的审计缓冲字节上限必须拒绝');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('max_buffered_bytes', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['shutdown_sweep_seconds' => 2.0, 'shutdown_report_seconds' => 1.0]);
    }

    public function testRejectsMalformedEnabledFlag(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['enabled' => 'sometimes']);
    }

    public function testRejectsMalformedFloatIntervalInsteadOfTruncatingIt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['shutdown_report_seconds' => '1m']);
    }

    public function testProductionCannotDisableAuditRuntime(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['enabled' => false], true);
    }
}
