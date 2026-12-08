<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\PdoError;

final class PdoErrorTest extends TestCase
{
    public function testMysqlDisconnectCodesAreConnectionFailures(): void
    {
        foreach ([1927, 4031] as $driverCode) {
            $error = new \PDOException('driver disconnect', 0);
            $error->errorInfo = ['HY000', $driverCode, 'driver disconnect'];

            self::assertTrue(PdoError::isConnectionFailure($error));
        }
    }

    public function testConstraintErrorIsNotConnectionFailure(): void
    {
        $error = new \PDOException('duplicate key', 0);
        $error->errorInfo = ['23000', 1062, 'duplicate key'];

        self::assertFalse(PdoError::isConnectionFailure($error));
    }
}
