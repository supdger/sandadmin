<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Log\RedactingErrorLog;

final class RedactingErrorLogTest extends TestCase
{
    public function testNativeErrorLogOutputUsesSharedRedactionRules(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sand-error-log-');
        if ($path === false) {
            self::fail('无法创建临时日志文件');
        }
        $previous = ini_get('error_log');
        ini_set('error_log', $path);
        try {
            RedactingErrorLog::write('token=native-secret-52 手机号 13812345678');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
        }

        $output = file_get_contents($path);
        unlink($path);
        self::assertIsString($output);
        self::assertStringNotContainsString('native-secret-52', $output);
        self::assertStringNotContainsString('13812345678', $output);
        self::assertStringContainsString('token=[REDACTED]', $output);
        self::assertStringContainsString('138****5678', $output);
    }
}
