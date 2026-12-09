<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\SandIam;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\SandIam\IamSql;

final class IamSqlTest extends TestCase
{
    public function testNaiveDatabaseTimeIsReadAsUtcIndependentOfPhpTimezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        try {
            self::assertSame(
                strtotime('2026-12-09 06:00:00 UTC'),
                IamSql::timeStamp('2026-12-09 06:00:00'),
            );
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testTimezoneAwareDatabaseTimeKeepsOwnOffset(): void
    {
        self::assertSame(
            strtotime('2026-12-09 06:00:00 UTC'),
            IamSql::timeStamp('2026-12-09 06:00:00+00:00'),
        );
    }
}
