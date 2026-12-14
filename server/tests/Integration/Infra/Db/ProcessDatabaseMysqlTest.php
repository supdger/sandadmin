<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\RuntimeGuardMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Tests\Support\ManualTicker;
use Webman\Http\Request;
use Webman\Http\Response;

/** 进程连接账本的真实 MySQL 行为：MySQL 使用 MySQL 驱动，不复用 PostgreSQL 方言接缝。 */
#[Group('mysql')]
final class ProcessDatabaseMysqlTest extends TestCase
{
    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || !str_starts_with(strtolower($url), 'mysql://')) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 MySQL');
        }
    }

    public function testMysqlConnectionIsSharedByPdoAndMysqlDbalDriver(): void
    {
        $database = self::database();
        $database->beginUse();
        $pdo = $database->pdo();
        $dbal = $database->dbal();

        self::assertSame('mysql', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        self::assertInstanceOf(AbstractMySQLPlatform::class, $dbal->getDatabasePlatform());
        self::assertSame(1, self::one($dbal->fetchOne('SELECT 1')));
        self::assertSame($pdo, $dbal->getNativeConnection());

        $database->beginUse();
        self::assertSame($pdo, $database->pdo(), '健康连接在下一执行单元仍应复用');
        self::assertSame(self::connectionId($pdo), self::connectionId($database->pdo()));
    }

    public function testProcessDatabaseDbalUsesMysqlPlatform(): void
    {
        $dbal = (new ProcessDatabase(self::config()))->dbal();

        self::assertInstanceOf(AbstractMySQLPlatform::class, $dbal->getDatabasePlatform());
        self::assertSame(1, self::one($dbal->fetchOne('SELECT 1')));
    }

    public function testTerminatedConnectionIsRebuiltOnNextUse(): void
    {
        $database = self::database();
        $database->beginUse();
        $oldPdo = $database->pdo();
        $oldId = self::connectionId($oldPdo);
        $oldDbal = $database->dbal();

        $control = self::rawPdo();
        $control->exec('KILL ' . $oldId);
        usleep(200000);

        $database->beginUse();
        $rebuiltPdo = $database->pdo();
        self::assertNotSame($oldPdo, $rebuiltPdo);
        self::assertNotSame($oldId, self::connectionId($rebuiltPdo));
        self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')));
        self::assertSame($oldDbal, $database->dbal(), 'DBAL 代理包装应跨物理重连保持稳定');
        $settings = $rebuiltPdo->query('SELECT @@session.time_zone AS time_zone, @@session.max_execution_time AS max_execution_time');
        self::assertNotFalse($settings);
        $session = $settings->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($session);
        self::assertSame('+00:00', self::rowString($session, 'time_zone'), '重连后必须重新核验会话时区');
        self::assertSame(5000, self::rowInt($session, 'max_execution_time'), '重连后必须重新核验执行时限');
    }

    public function testRuntimeGuardRejectsRequestThatLeavesTransactionOpen(): void
    {
        $database = self::database();
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(
            new RequestContextStore(),
            new ProcessRecycle(0, 0),
            $drain,
            $database,
        );
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function () use ($database): Response {
                $database->pdo()->beginTransaction();

                return new Response(200, [], 'ok');
            });
            self::fail('请求结束残留事务必须让请求失败');
        } catch (TransactionResidueException) {
            self::assertFalse($database->pdo()->inTransaction());
        }
        self::assertSame(0, $drain->inFlightRequests());
    }


    public function testRuntimeSessionSettingsAreVerifiedOnConnect(): void
    {
        $database = self::database();
        $statement = $database->pdo()->query(
            'SELECT @@session.time_zone AS time_zone, @@session.sql_mode AS sql_mode, '
            . '@@session.transaction_isolation AS transaction_isolation, @@session.max_execution_time AS max_execution_time, '
            . '@@session.innodb_lock_wait_timeout AS innodb_lock_wait_timeout, @@session.lock_wait_timeout AS lock_wait_timeout, '
            . '@@session.character_set_connection AS character_set_connection'
        );
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('+00:00', self::rowString($row, 'time_zone'));
        self::assertStringContainsString('ONLY_FULL_GROUP_BY', strtoupper(self::rowString($row, 'sql_mode')));
        self::assertStringContainsString('STRICT_ALL_TABLES', strtoupper(self::rowString($row, 'sql_mode')));
        self::assertSame('READ-COMMITTED', strtoupper(self::rowString($row, 'transaction_isolation')));
        self::assertSame(5000, self::rowInt($row, 'max_execution_time'));
        self::assertSame(5, self::rowInt($row, 'innodb_lock_wait_timeout'));
        self::assertSame(5, self::rowInt($row, 'lock_wait_timeout'));
        self::assertSame('utf8mb4', strtolower(self::rowString($row, 'character_set_connection')));
        $database->close();
    }

    public function testClosingPhysicalSessionStalesPreparedStatements(): void
    {
        $database = self::database();
        $driverStatement = $database->dbal()->prepare('SELECT 1')->getWrappedStatement();
        $database->close();

        $this->expectException(\Doctrine\DBAL\Driver\Exception::class);
        $driverStatement->execute();
    }

    public function testClosingPhysicalSessionStalesDirectPdoPreparedStatements(): void
    {
        $database = self::database();
        $statement = $database->pdo()->prepare('SELECT 1');
        self::assertNotFalse($statement);
        $database->close();

        $this->expectException(\PDOException::class);
        $statement->execute();
    }

    public function testDbalAndDirectSlowQueriesAreEachRecordedExactlyOnce(): void
    {
        $database = self::database();
        $logFile = tempnam(sys_get_temp_dir(), 'sand-slow-');
        self::assertIsString($logFile);
        $previous = ini_set('error_log', $logFile);
        try {
            $database->dbal()->prepare('SELECT SLEEP(1.1)')->executeQuery();
            $database->pdo()->prepare('SELECT SLEEP(1.1)')->execute();
        } finally {
            if (is_string($previous)) {
                ini_set('error_log', $previous);
            }
        }
        $lines = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
        unlink($logFile);
        $dbalEvents = array_filter($lines, static fn (string $line): bool => str_contains($line, '"entry":"dbal_prepared_execute"'));
        $directEvents = array_filter($lines, static fn (string $line): bool => str_contains($line, '"entry":"pdo_prepared_execute"'));
        self::assertCount(1, $dbalEvents, 'DBAL 慢查询必须只记录一次');
        self::assertCount(1, $directEvents, 'PDO 直连慢查询必须只记录一次');
    }

    /** @param array<array-key, mixed> $row */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }

        return '';
    }

    /** @param array<array-key, mixed> $row */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int)$value;
        }

        return 0;
    }

    private static function one(mixed $value): int
    {
        self::assertTrue($value === 1 || $value === '1');

        return 1;
    }

    private static function connectionId(\PDO $pdo): int
    {
        $statement = $pdo->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($statement);
        $id = $statement->fetchColumn();
        self::assertNotFalse($id);

        return (int) $id;
    }

    private static function database(): ProcessDatabase
    {
        return new ProcessDatabase(self::config());
    }

    private static function rawPdo(): \PDO
    {
        $config = DatabaseConfig::normalize(self::config());

        return new \PDO(
            DatabaseConfig::buildPdoDsn($config),
            $config['user'],
            $config['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /** @return array{url: string, connect_timeout: int} */
    private static function config(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);

        return ['url' => $url, 'connect_timeout' => 2, 'app_env' => 'test'];
    }
}
