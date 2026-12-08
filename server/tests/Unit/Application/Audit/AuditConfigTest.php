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
        self::assertSame(1.0, $config->flushSeconds);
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

    public function testRejectsMalformedEnabledFlag(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['enabled' => 'sometimes']);
    }

    public function testProductionCannotDisableAuditRuntime(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AuditConfig::fromArray(['enabled' => false], true);
    }

    public function testConfigFileRejectsInvalidValuesBeforeWorkerFork(): void
    {
        $key = 'SAND_AUDIT_BATCH_SIZE';
        $previous = getenv($key);
        putenv($key . '=0');
        try {
            $this->expectException(\InvalidArgumentException::class);
            require dirname(__DIR__, 4) . '/config/audit.php';
        } finally {
            putenv($previous === false ? $key : $key . '=' . $previous);
        }
    }
}
