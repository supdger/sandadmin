<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Workerman\Worker;

/** Workerman 框架日志依赖上游内置容量上限，版本升级时不能丢。 */
final class WorkerLogCapTest extends TestCase
{
    public function testFrameworkLogHasBoundedDefault(): void
    {
        $property = new ReflectionProperty(Worker::class, 'logFileMaxSize');
        $limit = $property->getValue();

        self::assertIsInt($limit);
        self::assertGreaterThan(0, $limit);
        self::assertLessThanOrEqual(10 * 1024 * 1024, $limit);
    }
}
