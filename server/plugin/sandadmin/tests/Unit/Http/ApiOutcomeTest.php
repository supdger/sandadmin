<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\Db\DatabaseFailure;

final class ApiOutcomeTest extends TestCase
{
    public function testConnectionFailureBecomesDependencyUnavailable(): void
    {
        $pdo = new \PDOException('SQLSTATE[08001] connection refused');
        $wrapped = new \RuntimeException('数据库连接建立失败', 0, $pdo);

        self::assertTrue(DatabaseFailure::isConnectionFailure($wrapped));
        $outcome = ApiOutcome::unexpected($wrapped, 'req-test');

        self::assertSame(503, $outcome['status']);
        self::assertSame(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, $outcome['body']['code']);
    }

    public function testOrdinaryBugStaysInternalError(): void
    {
        $outcome = ApiOutcome::unexpected(new \LogicException('boom'), 'req-test');

        self::assertSame(500, $outcome['status']);
        self::assertSame(ErrorCodeRegistry::INTERNAL_ERROR, $outcome['body']['code']);
    }
}
