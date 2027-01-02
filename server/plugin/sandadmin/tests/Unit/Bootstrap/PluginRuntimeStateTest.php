<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\PluginActivation;
use Sandadmin\Module\Package\PluginRuntimeState;

final class PluginRuntimeStateTest extends TestCase
{
    public function testAbsentPluginReportsMissingFiles(): void
    {
        self::assertSame(PluginRuntimeState::FilesMissing, (new PluginActivation())->runtimeState('sand-ghost'));
    }
}
