<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Cli;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\Redactor;
use Sandadmin\Infra\Cli\CliOutput;
use Sandadmin\Infra\Log\LogRedactor;

final class CliOutputTest extends TestCase
{
    public function testCliAndLogUseSameRedactorRules(): void
    {
        $redactor = new Redactor();
        $text = 'authorization: Bearer shared-secret-31 手机号 13812345678';
        $expected = $redactor->redactText($text);

        ob_start();
        (new CliOutput($redactor))->line($text);
        $cli = ob_get_clean();
        $record = (new LogRedactor($redactor))(['message' => $text, 'context' => [], 'extra' => []]);

        self::assertSame($expected . "\n", $cli);
        self::assertSame($expected, $record['message']);
        self::assertStringNotContainsString('shared-secret-31', $expected);
        self::assertStringNotContainsString('13812345678', $expected);
    }

    public function testJsonOutputRedactsNestedSensitiveFields(): void
    {
        ob_start();
        (new CliOutput())->json([
            'password' => 'cli-secret-41',
            'nested' => ['phone' => '13812345678'],
        ]);
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringNotContainsString('cli-secret-41', $output);
        self::assertStringNotContainsString('13812345678', $output);
        self::assertStringContainsString('[REDACTED]', $output);
        self::assertStringContainsString('138****5678', $output);
    }

    public function testLineOutputMasksFreeTextCredentials(): void
    {
        ob_start();
        (new CliOutput())->line('token=cli-free-secret-43');
        $output = ob_get_clean();

        self::assertSame('token=[REDACTED]' . "\n", $output);
    }
}
