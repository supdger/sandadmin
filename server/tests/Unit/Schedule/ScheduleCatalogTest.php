<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\ScheduleCatalog;
use Sandadmin\Schedule\ScheduleHandler;
use Sandadmin\Schedule\ScheduleSpec;

final class ScheduleCatalogTest extends TestCase
{
    public function testHostDefinitionsAndHandlersAreRegisteredAsPairs(): void
    {
        $definitions = ScheduleCatalog::hostDefinitions();
        $handlers = ScheduleCatalog::hostHandlers();

        self::assertNotEmpty($definitions);
        self::assertSame(array_keys($definitions), array_keys($handlers));
        foreach ($definitions as $spec) {
            self::assertInstanceOf(ScheduleSpec::class, $spec);
        }
        foreach ($handlers as $handler) {
            self::assertInstanceOf(ScheduleHandler::class, $handler);
        }
    }
}
