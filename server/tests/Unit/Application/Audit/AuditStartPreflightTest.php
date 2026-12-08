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

    public function testWebmanServiceStartUsesCurrentEntryPreflight(): void
    {
        $previous = self::currentArgv();
        $_SERVER['argv'] = ['webman', 'start'];
        try {
            $this->expectException(\InvalidArgumentException::class);
            AuditStartPreflight::assertCurrentEntry(['batch_size' => 0]);
        } finally {
            self::restoreArgv($previous);
        }
    }

    public function testStartFileWithoutArgumentsUsesCurrentEntryPreflight(): void
    {
        $previous = self::currentArgv();
        $_SERVER['argv'] = ['start.php'];
        try {
            $this->expectException(\InvalidArgumentException::class);
            AuditStartPreflight::assertCurrentEntry(['batch_size' => 0]);
        } finally {
            self::restoreArgv($previous);
        }
    }

    public function testDaemonFlagBeforeStartStillUsesCurrentEntryPreflight(): void
    {
        $previous = self::currentArgv();
        $_SERVER['argv'] = ['start.php', '-d', 'start'];
        try {
            $this->expectException(\InvalidArgumentException::class);
            AuditStartPreflight::assertCurrentEntry(['batch_size' => 0]);
        } finally {
            self::restoreArgv($previous);
        }
    }

    public function testNonServiceCommandSkipsCurrentEntryPreflight(): void
    {
        $previous = self::currentArgv();
        $_SERVER['argv'] = ['webman', 'make:controller'];
        try {
            AuditStartPreflight::assertCurrentEntry(['batch_size' => 0]);
            $this->addToAssertionCount(1);
        } finally {
            self::restoreArgv($previous);
        }
    }

    /** @return array<array-key, mixed>|null */
    private static function currentArgv(): ?array
    {
        $argv = $_SERVER['argv'] ?? null;

        return is_array($argv) ? $argv : null;
    }

    /** @param array<array-key, mixed>|null $previous */
    private static function restoreArgv(?array $previous): void
    {
        if ($previous === null) {
            unset($_SERVER['argv']);
            return;
        }
        $_SERVER['argv'] = $previous;
    }
}
