<?php

declare(strict_types=1);

namespace plugin\sandoa\tests;

use PDO;
use plugin\sandoa\app\support\BusinessClock;

final class TestSchema
{
    public static function pdo(bool $withSpatialRegistry = true): PDO
    {
        $dsn = getenv('OA_TEST_DSN');
        if (is_string($dsn) && $dsn !== '') {
            $pdo = new PDO($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        } else {
            $pdo = new PDO('sqlite::memory:');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        foreach (['oa_lease_status_logs', 'oa_contract_assets', 'oa_contracts', 'oa_assets', 'spatial_usage_registry'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        self::migrate($pdo);
        if ($withSpatialRegistry) {
            $auto = $driver === 'mysql' ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $engine = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
            $pdo->exec('CREATE TABLE spatial_usage_registry (
                id ' . $auto . ',
                spatial_node_id BIGINT NOT NULL,
                resource_type VARCHAR(64) NOT NULL,
                resource_id BIGINT NOT NULL,
                lock_level VARCHAR(32) NOT NULL,
                create_time TIMESTAMP NULL,
                released_at TIMESTAMP NULL
            )' . $engine);
        }

        return $pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        $files = glob(dirname(__DIR__) . '/migrations/*.sql');
        if ($files === false) {
            throw new \RuntimeException('迁移目录不可读');
        }
        sort($files);
        foreach ($files as $file) {
            if (str_ends_with($file, '.down.sql')) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException('迁移文件不可读');
            }
            $sql = preg_replace('/^--[^\n]*(?:\r?\n|$)/m', '', $sql);
            foreach (explode(';', (string) $sql) as $statement) {
                $statement = trim($statement);
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
        }
    }

    /** @return array<string, mixed> */
    public static function actor(): array
    {
        return ['id' => '1', 'name' => 'admin', 'permissions' => ['*'], 'is_super' => true];
    }

    public static function date(int $days): string
    {
        return BusinessClock::dateOffset($days);
    }
}
