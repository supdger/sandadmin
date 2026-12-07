<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\SlowQuery;
use Sandadmin\Infra\Db\SlowQueryPdo;
use Sandadmin\Infra\Db\SlowQueryPdoStatement;

final class SlowQueryTest extends TestCase
{

    public function testPdoShellCoversDirectPreparedExecutionPath(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('当前 PHP 缺少 pdo_sqlite');
        }
        $pdo = new SlowQueryPdo('sqlite::memory:', null, null, [], 'sqlite');
        $statement = $pdo->prepare('SELECT 1');

        self::assertInstanceOf(SlowQueryPdoStatement::class, $statement);
        self::assertTrue($statement->execute());
    }

    public function testFingerprintNormalizesLiteralsAndNeverContainsSqlText(): void
    {
        $first = SlowQuery::event('dbal_prepared_execute', 'pdo_pgsql', "SELECT * FROM users WHERE phone = '13800000000' AND id = 42", 1200.4);
        $second = SlowQuery::event('dbal_prepared_execute', 'pdo_pgsql', " select * from users where phone = '13900000000' and id = 43 ", 1200.4);

        self::assertSame($first['fingerprint'], $second['fingerprint']);
        $encoded = json_encode($first, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('13800000000', $encoded);
        self::assertStringNotContainsString('SELECT', $encoded);
        self::assertSame('db_slow_query', $first['event']);
        self::assertSame('ok', $first['result']);
        self::assertSame(1200, $first['elapsed_ms']);
    }

    public function testNoteWritesOnlyThresholdCrossingFingerprintEvent(): void
    {
        $file = sys_get_temp_dir() . '/sandadmin-slow-query-' . bin2hex(random_bytes(4)) . '.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $file);
        try {
            SlowQuery::note('pdo_exec', 'pdo_mysql', "DELETE FROM users WHERE phone = '13800000000'", 999.9);
            SlowQuery::note('pdo_exec', 'pdo_mysql', "DELETE FROM users WHERE phone = '13800000000'", 1000.0);
        } finally {
            if (is_string($previous)) {
                ini_set('error_log', $previous);
            }
        }

        $content = file_get_contents($file);
        self::assertIsString($content);
        self::assertSame(1, substr_count($content, 'db_slow_query'));
        self::assertStringNotContainsString('13800000000', $content);
        self::assertStringNotContainsString('DELETE FROM', $content);
    }
}
