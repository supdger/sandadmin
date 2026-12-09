<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Security;

use PHPUnit\Framework\TestCase;

/** 敏感材料不进日志的机械回归：安全实现只允许记录异常类名与 request_id。 */
final class SecurityNoLogTest extends TestCase
{
    public function testSecurityImplementationDoesNotLogSecretsOrExceptionDetails(): void
    {
        $files = array_merge(
            glob(__DIR__ . '/../../../../src/Application/Security/*.php') ?: [],
            glob(__DIR__ . '/../../../../src/Domain/Security/*.php') ?: [],
            glob(__DIR__ . '/../../../../src/Infra/Security/*.php') ?: [],
            [__DIR__ . '/../../../../src/Http/SecurityController.php'],
        );
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            foreach (preg_split('/\r?\n/', $source) ?: [] as $line) {
                if (!str_contains($line, 'error_log') && !str_contains($line, 'logger')) {
                    continue;
                }
                self::assertStringNotContainsString('getMessage', $line, $file);
                self::assertStringNotContainsString('password', strtolower($line), $file);
                self::assertStringNotContainsString('secret', strtolower($line), $file);
                self::assertStringNotContainsString('recovery', strtolower($line), $file);
                self::assertStringNotContainsString('otpauth', strtolower($line), $file);
                self::assertStringNotContainsString('code', strtolower($line), $file);
            }
        }
    }
}
