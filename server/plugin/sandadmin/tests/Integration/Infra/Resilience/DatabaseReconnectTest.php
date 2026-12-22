<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Observability\MetricsRegistry;

/** 真实数据库连接闪断演练：由服务端 kill 当前会话，再验证进程连接账本重建物理连接。 */
final class DatabaseReconnectTest extends TestCase
{
    public function testServerKilledConnectionReconnects(): void
    {
        $config = self::databaseConfig();
        $normalized = DatabaseConfig::normalize($config);
        $registry = new MetricsRegistry();
        $database = new ProcessDatabase($config, DatabaseSession::PURPOSE_RUNTIME, null, 'default', $registry);
        $pdo = $database->pdo();
        self::assertSame(1, self::selectInteger($pdo, 'SELECT 1'));
        self::assertSame(1, self::integerValue($database->dbal()->executeQuery('SELECT 1')->fetchOne()));
        self::assertStringContainsString('sandadmin_db_queries_total{connection="default",driver="' . $normalized['driver'] . '",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"}', $registry->render());
        $beforeId = self::connectionId($pdo, $normalized['driver']);

        $admin = new \PDO(
            DatabaseConfig::buildPdoDsn($normalized),
            $normalized['user'],
            $normalized['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        if ($normalized['driver'] === 'pdo_pgsql') {
            $admin->query('SELECT pg_terminate_backend(' . $beforeId . ')');
        } else {
            $admin->exec('KILL ' . $beforeId);
        }

        $database->beginUse();
        $reconnected = $database->pdo();
        self::assertSame(1, self::selectInteger($reconnected, 'SELECT 1'));
        $afterId = self::connectionId($reconnected, $normalized['driver']);
        self::assertNotSame($beforeId, $afterId);
        $database->close();
    }

    /** @return array{url: string, connect_timeout: int} */
    private static function databaseConfig(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('数据库故障演练必须设置 SAND_TEST_DB_URL');
        }

        return ['url' => $url, 'connect_timeout' => 2];
    }

    private static function integerValue(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\\d+$/', $value) === 1)) {
            throw new \RuntimeException('数据库整数结果不可读');
        }

        return (int) $value;
    }

    private static function selectInteger(\PDO $pdo, string $sql): int
    {
        $value = self::firstColumn($pdo, $sql);
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\\d+$/', $value) === 1)) {
            throw new \RuntimeException('数据库整数结果不可读');
        }

        return (int) $value;
    }

    private static function firstColumn(\PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if (!$statement instanceof \PDOStatement) {
            throw new \RuntimeException('数据库查询不可读');
        }

        return $statement->fetchColumn();
    }

    /** @param 'pdo_mysql'|'pdo_pgsql' $driver */
    private static function connectionId(\PDO $pdo, string $driver): int
    {
        $sql = $driver === 'pdo_pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()';
        $id = self::firstColumn($pdo, $sql);
        if (!is_numeric($id)) {
            throw new \RuntimeException('数据库会话号不可读');
        }

        return (int) $id;
    }
}
