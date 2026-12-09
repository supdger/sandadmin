<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Task\InvalidTaskException;
use Sandadmin\Task\TaskWorkerControl;

final class TaskWorkerControlTest extends TestCase
{
    public function testShutdownStopsNewClaimsButWaitsForInFlightTask(): void
    {
        $control = new TaskWorkerControl(30);
        self::assertTrue($control->canClaim());

        $control->beginTask();
        $control->beginShutdown();

        self::assertFalse($control->canClaim());
        self::assertTrue($control->shouldWait());
        $control->endTask();
        self::assertFalse($control->shouldWait());
    }

    public function testDrainTimeoutStopsWaiting(): void
    {
        $control = new TaskWorkerControl(1);
        $control->beginTask();
        $control->beginShutdown();
        usleep(1100000);

        self::assertTrue($control->drainTimedOut());
        self::assertFalse($control->shouldWait());
    }

    public function testTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidTaskException::class);
        new TaskWorkerControl(0);
    }
}
