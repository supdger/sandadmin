<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\IdNodeDialect;

/** bytea/varbinary 还原：PostgreSQL 文本 hex 只在 66 字节完整字面量时解码，MySQL 原始字节逐字节保留。 */
final class IdNodeDialectTest extends TestCase
{
    public function testMysqlRawTokenBeginningWithMarkerIsNotDecoded(): void
    {
        $raw = '\\x' . str_repeat("\x01", 30);
        self::assertSame(32, strlen($raw));
        self::assertSame($raw, IdNodeDialect::Mysql->binaryString($raw));
    }

    public function testPostgresHexLiteralDecodesOnlyFullRepresentation(): void
    {
        $raw = random_bytes(32);
        self::assertSame($raw, IdNodeDialect::Postgres->binaryString('\\x' . bin2hex($raw)));
    }
}
