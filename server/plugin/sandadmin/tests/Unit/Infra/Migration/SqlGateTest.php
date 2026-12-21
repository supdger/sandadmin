<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;

/** SQL PHPStan 探针必须判红：证明规则真实接入而不是只存在文件。 */
final class SqlGateTest extends TestCase
{
    public function testSqlRuleProbeIsRejected(): void
    {
        $server = dirname(__DIR__, 6);
        $command = 'cd ' . escapeshellarg($server)
            . ' && vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist plugin/sandadmin/phpstan-probes --no-progress --error-format=raw 2>&1';
        exec($command, $output, $code);
        $text = implode("\n", $output);
        self::assertNotSame(0, $code, $text);
        self::assertStringContainsString('禁止把拼接/插值 SQL 直接交给 query()', $text);
        self::assertStringContainsString('禁止在业务代码内嵌 DDL', $text);
        self::assertStringContainsString('禁止业务 SQL 使用 SELECT * FROM 表', $text);
    }
}
