<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Mcp\ToolSpec;
use Sandadmin\Domain\Mcp\ToolTier;
use Sandadmin\Http\McpController;

/** 执行档开关：配置缺失时必须回落到只读工具面。 */
final class McpWriteGateTest extends TestCase
{
    public function testWriteToolsHiddenByDefault(): void
    {
        $method = new \ReflectionMethod(McpController::class, 'specs');
        $specs = $method->invoke(new McpController());
        self::assertIsArray($specs);
        self::assertNotEmpty($specs);
        foreach ($specs as $spec) {
            self::assertInstanceOf(ToolSpec::class, $spec);
            self::assertSame(ToolTier::Read, $spec->tier, $spec->name);
        }
    }

    public function testWriteSwitchDefaultsOff(): void
    {
        $config = require self::repoRoot() . '/server/plugin/sandadmin/config/mcp.php';
        self::assertIsArray($config);
        $dev = $config['dev'] ?? [];
        self::assertIsArray($dev);
        self::assertFalse($dev['write_enabled'] ?? true);
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }
}
