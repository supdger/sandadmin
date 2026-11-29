<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/** systemd 单元模板：崩溃重启、熔断与路径占位的行为契约。 */
final class SystemdUnitTemplateTest extends TestCase
{
    private const UNIT_FILE = '/server/deploy/systemd/sandadmin.service.example';

    public function testRestartAndStartLimitUseCurrentSystemdSemantics(): void
    {
        $sections = self::sections();

        self::assertSame('always', $sections['Service']['Restart'] ?? null);
        self::assertSame('1', $sections['Service']['RestartSec'] ?? null);
        self::assertSame('30', $sections['Unit']['StartLimitIntervalSec'] ?? null);
        self::assertSame('5', $sections['Unit']['StartLimitBurst'] ?? null);
        self::assertArrayNotHasKey('StartLimitIntervalSec', $sections['Service']);
        self::assertArrayNotHasKey('StartLimitBurst', $sections['Service']);
    }

    public function testServiceTracksWebmanMasterWithPidFile(): void
    {
        $sections = self::sections();
        $service = $sections['Service'];

        self::assertSame('forking', $service['Type']);
        self::assertSame('sandadmin', $service['User']);
        self::assertSame('sandadmin', $service['Group']);
        self::assertSame('/opt/sandadmin/server', $service['WorkingDirectory']);
        self::assertSame(
            '/usr/bin/env php /opt/sandadmin/server/start.php start -d',
            $service['ExecStart'],
        );
        self::assertSame(
            '/usr/bin/env php /opt/sandadmin/server/start.php stop',
            $service['ExecStop'],
        );
        self::assertSame('/opt/sandadmin/server/runtime/webman.pid', $service['PIDFile']);
    }

    public function testTemplateIsNotAnInstaller(): void
    {
        $content = self::content();

        self::assertStringNotContainsString('systemctl', $content);
        self::assertStringNotContainsString('/etc/systemd/system', $content);
        self::assertStringContainsString('不安装、不启用', $content);
    }

    /** @return array<string, array<string, string>> */
    private static function sections(): array
    {
        $sections = [];
        $section = '';
        foreach (explode("\n", self::content()) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^\[(Unit|Service|Install)\]$/', $line, $matches) === 1) {
                $section = $matches[1];
                $sections[$section] ??= [];
                continue;
            }
            $pair = explode('=', $line, 2);
            if ($section !== '' && count($pair) === 2) {
                $sections[$section][$pair[0]] = $pair[1];
            }
        }

        return $sections;
    }

    private static function content(): string
    {
        $path = dirname(__DIR__, 4) . self::UNIT_FILE;
        $content = file_get_contents($path);
        self::assertIsString($content);

        return $content;
    }
}
