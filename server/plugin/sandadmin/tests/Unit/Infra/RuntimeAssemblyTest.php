<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\KernelPaths;
use Sandadmin\Infra\RuntimeAssembly;

/** 没有装配代次的宿主也要给出稳定标识，否则前端会反复提示刷新。 */
final class RuntimeAssemblyTest extends TestCase
{
    public function testHostWithoutGenerationHasStableIdentity(): void
    {
        $paths = KernelPaths::fromHostRoot(dirname(__DIR__, 5));
        $assembly = RuntimeAssembly::current($paths);

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $assembly->sha256);
        self::assertSame('host-' . substr($assembly->sha256, 0, 32), $assembly->releaseId);
        self::assertEquals($assembly, RuntimeAssembly::current($paths));
    }
}
