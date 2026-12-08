<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Audit\AuditRelayWorker;
use Webman\Config;

final class AuditRelayWorkerTest extends TestCase
{
    public function testUninstalledHostSkipsRelayLifecycleWithoutDatabase(): void
    {
        Config::clear();
        $relay = new AuditRelayWorker();
        $worker = new \stdClass();

        $relay->onWorkerStart($worker);
        $relay->onWorkerReload($worker);
        $relay->onWorkerStop($worker);

        self::addToAssertionCount(1);
    }
}
