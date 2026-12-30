<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\PluginName;

final class PluginNameTest extends TestCase
{
    public function testDistinctNamesDoNotConflict(): void
    {
        self::assertSame([], PluginName::conflicts([]));
        self::assertSame([], PluginName::conflicts(['sand-foo', 'sand-bar', 'sandfoobar']));
    }

    public function testEveryGroupSharingOneNameIsReported(): void
    {
        $conflicts = PluginName::conflicts(['a-bc', 'ab-c', 'sand-foo', 'sandfoo', 'other']);

        self::assertCount(2, $conflicts);
        self::assertStringContainsString('a-bc、ab-c', $conflicts[0]);
        self::assertStringContainsString('sand-foo、sandfoo', $conflicts[1]);
    }

    public function testNameReservedByHostIsReported(): void
    {
        $conflicts = PluginName::conflicts(['sand-admin']);

        self::assertCount(1, $conflicts);
        self::assertStringContainsString('sandadmin、sand-admin', $conflicts[0]);
    }
}
