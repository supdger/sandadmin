<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\ScheduleWorker;
use Sandadmin\Task\TaskWorker;
use Sandadmin\Task\TaskWorkerControl;
use Workerman\Events\Select;
use Workerman\Timer;

/** 用真实 Workerman Timer 事件对象验证 stop/reload 入口与 drain 退出条件。 */
final class WorkerLifecycleTest extends TestCase
{
    protected function tearDown(): void
    {
        self::resetTimerEvent();
    }

    public function testTaskWorkerStopAndReloadBeginDrainAndCancelIdleTimer(): void
    {
        foreach (['onWorkerStop', 'onWorkerReload'] as $method) {
            $event = new Select();
            Timer::init($event);
            $worker = new TaskWorker();
            $worker->onWorkerStart(new \stdClass());
            self::assertSame(1, $event->getTimerCount());

            $worker->{$method}(new \stdClass());
            $control = self::controlOf($worker);
            self::assertTrue($control->isDraining());
            self::assertFalse($control->canClaim());
            self::assertSame(0, $event->getTimerCount());
        }
    }

    public function testScheduleWorkerStopAndReloadBeginDrainAndCancelIdleTimer(): void
    {
        foreach (['onWorkerStop', 'onWorkerReload'] as $method) {
            $event = new Select();
            Timer::init($event);
            $worker = new ScheduleWorker();
            $worker->onWorkerStart(new \stdClass());
            self::assertSame(1, $event->getTimerCount());

            $worker->{$method}(new \stdClass());
            $control = self::controlOf($worker);
            self::assertTrue($control->isDraining());
            self::assertFalse($control->canClaim());
            self::assertSame(0, $event->getTimerCount());
        }
    }

    public function testTaskWorkerWaitsForInFlightThenCancelsTimer(): void
    {
        $event = new Select();
        Timer::init($event);
        $worker = new TaskWorker();
        $worker->onWorkerStart(new \stdClass());
        $control = self::controlOf($worker);
        $control->beginTask();
        $worker->onWorkerStop(new \stdClass());
        self::assertSame(1, $event->getTimerCount(), '在途任务未完时不能立即退出');

        $control->endTask();
        $worker->tick(1, $control);
        self::assertSame(0, $event->getTimerCount());
    }

    public function testScheduleWorkerWaitsForInFlightThenCancelsTimer(): void
    {
        $event = new Select();
        Timer::init($event);
        $worker = new ScheduleWorker();
        $worker->onWorkerStart(new \stdClass());
        $control = self::controlOf($worker);
        $control->beginTask();
        $worker->onWorkerStop(new \stdClass());
        self::assertSame(1, $event->getTimerCount(), '在途调度未完时不能立即退出');

        $control->endTask();
        $worker->tick($control);
        self::assertSame(0, $event->getTimerCount());
    }

    private static function controlOf(object $worker): TaskWorkerControl
    {
        $property = new \ReflectionProperty($worker, 'control');
        $control = $property->getValue($worker);
        self::assertInstanceOf(TaskWorkerControl::class, $control);

        return $control;
    }

    private static function resetTimerEvent(): void
    {
        $property = new \ReflectionProperty(Timer::class, 'event');
        $property->setValue(null, null);
    }
}
