<?php

declare(strict_types=1);

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 生产迁移连接提供者：经统一传输、启动核验与迁移会话参数建立短生命周期连接。
 * 交付前先确认物理会话稳定、写主身份可证；MySQL 迁移会话显式开独立提交、严格模式与约束检查。
 */
final class DbalMigrationConnectionProvider implements MigrationConnectionProvider
{
    /** @var array<int, ProcessDatabase> */
    private array $sessions = [];

    /** @param null|\Closure(array<array-key, mixed>, string): \PDO $connector 复用既有物理会话时注入 */
    public function __construct(private readonly ?\Closure $connector = null)
    {
    }

    public function connect(string $dsn): Connection
    {
        $database = new ProcessDatabase(
            ['url' => $dsn, 'connect_timeout' => 5],
            DatabaseSession::PURPOSE_MIGRATION,
            connector: $this->connector,
        );
        $connection = $database->dbal();

        try {
            $dialect = MigrationDialect::fromConnection($connection);
            if ($dialect === MigrationDialect::Mysql) {
                $connection->executeStatement('SET SESSION autocommit = 1');
                $connection->executeStatement("SET SESSION sql_mode = '" . MigrationDialect::mysqlRequiredSqlMode() . "'");
                $connection->executeStatement('SET SESSION foreign_key_checks = 1');
                $connection->executeStatement('SET SESSION unique_checks = 1');
            }
            $before = MigrationLock::physicalSessionId($connection, $dialect);
            MigrationDownPolicy::probeTarget($connection, $dialect);
            $after = MigrationLock::physicalSessionId($connection, $dialect);
            if ($before !== $after) {
                throw new MigrationException('迁移连接物理会话在交付前换代，拒绝使用');
            }
            $this->sessions[spl_object_id($connection)] = $database;

            return $connection;
        } catch (\Throwable $error) {
            try {
                $database->close();
                $connection->close();
            } catch (\Throwable) {
                // 连接交付失败时，关闭失败不能掩盖原始拒绝原因
            }
            throw $error;
        }
    }

    /** 关闭本提供者发出的迁移会话；重复 close 按已关闭处理。 */
    public function closeConnection(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $database = $this->sessions[$id] ?? null;
        unset($this->sessions[$id]);
        $database?->close();
        $connection->close();
    }
}
