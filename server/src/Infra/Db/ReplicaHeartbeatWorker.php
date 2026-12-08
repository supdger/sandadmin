<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;

/** 每部署实例一个复制心跳与粘滞清理进程；没有配置副本时不占连接槽。 */
final class ReplicaHeartbeatWorker
{
    public function onWorkerStart(object $worker): void
    {
        unset($worker);
        if (!class_exists(\Workerman\Timer::class)) {
            throw new \RuntimeException('ReplicaHeartbeatWorker 需要 Workerman\\Timer');
        }
        \Workerman\Timer::add(2.0, function (): void {
            $this->tick();
        });
        \Workerman\Timer::add(30.0, function (): void {
            $this->cleanup();
        });
    }

    private function tick(): void
    {
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return;
            }
            foreach ($registry->definitions() as $definition) {
                if (!$definition->hasReplica() || $definition->epoch === null) {
                    continue;
                }
                $sample = $registry->sampleReplica($definition->logicalName);
                if ($sample instanceof ReplicaSample) {
                    $routed = $registry->maintenanceRouting($definition->logicalName);
                    if ($routed instanceof RoutedDatabase) {
                        self::advanceHeartbeat($routed->primaryForMaintenance(), RoutingDialect::fromDriver($definition->driver), $definition->tablePrefix . 'db_heartbeat', $definition->epoch);
                        $routed->heartbeat()->observe($sample, $definition->maxLagSeconds);
                    }
                }
            }
        } catch (\Throwable $error) {
            error_log('db_heartbeat tick 异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    private function cleanup(): void
    {
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return;
            }
            foreach ($registry->definitions() as $definition) {
                if (!$definition->hasReplica()) {
                    continue;
                }
                $routed = $registry->maintenanceRouting($definition->logicalName);
                if (!$routed instanceof RoutedDatabase) {
                    continue;
                }
                $stickiness = new WriteStickiness(
                    $routed->primaryForMaintenance(),
                    RoutingDialect::fromDriver($definition->driver),
                    $registry->deploymentDomain(),
                    $definition->logicalName,
                    $definition->stickySeconds,
                    $definition->tablePrefix . 'db_sticky',
                );
                $stickiness->cleanup(200);
            }
        } catch (\Throwable $error) {
            error_log('db_sticky cleanup 异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    /** 多实例并行时用数据库行条件保证每 2 秒最多推进一次。 */
    public static function advanceHeartbeat(Connection $connection, RoutingDialect $dialect, string $table, string $epoch): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $epoch) !== 1) {
            throw new \InvalidArgumentException('心跳代次非法');
        }
        $now = $dialect->currentTime();
        if ($dialect->isMysql()) {
            $connection->executeStatement(
                'INSERT INTO ' . $table . ' (id, epoch_key, sequence_no, heartbeat_time, create_time, update_time, delete_time)'
                . ' VALUES (1, :epoch, 1, ' . $now . ', ' . $now . ', ' . $now . ', NULL)'
                . ' ON DUPLICATE KEY UPDATE epoch_key = epoch_key',
                ['epoch' => $epoch],
            );
            $connection->executeStatement(
                'UPDATE ' . $table . ' SET sequence_no = sequence_no + 1, heartbeat_time = ' . $now . ', update_time = ' . $now
                . ' WHERE id = 1 AND epoch_key = :epoch AND update_time <= ' . $now . ' - ' . $dialect->intervalSeconds(2),
                ['epoch' => $epoch],
            );
            $connection->executeStatement(
                'UPDATE ' . $table . ' SET epoch_key = :epoch, sequence_no = 1, heartbeat_time = ' . $now . ', update_time = ' . $now
                . ' WHERE id = 1 AND epoch_key <> :epoch AND update_time <= ' . $now . ' - ' . $dialect->intervalSeconds(30),
                ['epoch' => $epoch],
            );

            return;
        }
        $connection->executeStatement(
            'INSERT INTO ' . $table . ' (id, epoch_key, sequence_no, heartbeat_time, create_time, update_time, delete_time)'
            . ' VALUES (1, :epoch, 1, ' . $now . ', ' . $now . ', ' . $now . ', NULL)'
            . ' ON CONFLICT (id) DO UPDATE SET sequence_no = ' . $table . '.sequence_no + 1, heartbeat_time = ' . $now . ', update_time = ' . $now
            . ' WHERE ' . $table . '.epoch_key = EXCLUDED.epoch_key AND ' . $table . '.update_time <= ' . $now . ' - ' . $dialect->intervalSeconds(2),
            ['epoch' => $epoch],
        );
        $connection->executeStatement(
            'UPDATE ' . $table . ' SET epoch_key = :epoch, sequence_no = 1, heartbeat_time = ' . $now . ', update_time = ' . $now
            . ' WHERE id = 1 AND epoch_key <> :epoch AND update_time <= ' . $now . ' - ' . $dialect->intervalSeconds(30),
            ['epoch' => $epoch],
        );
    }

    /** 采集一次主从联合样本；复制源细目由授权集成夹具复核，失败一律返回不可用样本。 */
    public static function sample(Connection $primary, Connection $replica, ConnectionDefinition $definition): ReplicaSample
    {
        $monotonic = self::monotonicTime();
        try {
            $dialect = RoutingDialect::fromDriver($definition->driver);
            $table = $definition->tablePrefix . 'db_heartbeat';
            $epoch = $definition->epoch;
            if ($epoch === null) {
                return ReplicaSample::unavailable($monotonic);
            }
            $primaryWritable = self::truthy($primary->fetchOne($dialect->writableProbeSql()));
            $replicaReadOnly = self::truthy($replica->fetchOne($dialect->readOnlyProbeSql()));
            $primaryRow = self::heartbeatRow($primary, $dialect, $table);
            $replicaRow = self::heartbeatRow($replica, $dialect, $table);
            $replication = self::replicationActive($primary, $replica, $dialect, $primary->getParams());
            $sameEpoch = $primaryRow['epoch'] === $epoch && $replicaRow['epoch'] === $epoch;

            $replicationActive = $replication['active'] === true;
            $sameSource = $replication['same_source'] === true;

            return new ReplicaSample(
                $primaryWritable,
                $replicaReadOnly,
                $replicationActive,
                $sameSource,
                $sameEpoch,
                $primaryRow['sequence'],
                $replicaRow['sequence'],
                $primaryRow['now'],
                $replicaRow['heartbeat'],
                $monotonic,
                $primaryRow['heartbeat'],
            );
        } catch (\Throwable) {
            return ReplicaSample::unavailable($monotonic);
        }
    }

    /** @return array{epoch: string, sequence: int, heartbeat: float, now: float} */
    private static function heartbeatRow(Connection $connection, RoutingDialect $dialect, string $table): array
    {
        $heartbeatEpoch = $dialect->unixTimeExpression('heartbeat_time');
        $nowExpression = $dialect->isMysql() ? 'UNIX_TIMESTAMP(' . $dialect->currentTime() . ')' : 'EXTRACT(EPOCH FROM ' . $dialect->currentTime() . ')';
        $row = $connection->fetchAssociative(
            'SELECT epoch_key, sequence_no, ' . $heartbeatEpoch . ' AS heartbeat_epoch, ' . $nowExpression . ' AS now_epoch'
            . ' FROM ' . $table . ' WHERE id = 1 AND delete_time IS NULL',
        );
        if (!is_array($row)) {
            throw new \RuntimeException('心跳行缺失');
        }

        return [
            'epoch' => is_string($row['epoch_key'] ?? null) ? trim((string) $row['epoch_key']) : '',
            'sequence' => is_numeric($row['sequence_no'] ?? null) ? (int) $row['sequence_no'] : 0,
            'heartbeat' => is_numeric($row['heartbeat_epoch'] ?? null) ? (float) $row['heartbeat_epoch'] : 0.0,
            'now' => is_numeric($row['now_epoch'] ?? null) ? (float) $row['now_epoch'] : 0.0,
        ];
    }

    /**
     * @param array<array-key, mixed> $primaryParams
     * @return array{active: bool, same_source: bool}
     */
    private static function replicationActive(Connection $primary, Connection $replica, RoutingDialect $dialect, array $primaryParams): array
    {
        if (!$dialect->isMysql()) {
            $row = $replica->fetchAssociative('SELECT conninfo, status FROM pg_stat_wal_receiver LIMIT 1');
            if (!is_array($row)) {
                return ['active' => false, 'same_source' => false];
            }
            $active = ($row['status'] ?? null) === 'streaming' && !self::truthy($replica->fetchOne('SELECT pg_is_wal_replay_paused()'));
            $logicalCount = $replica->fetchOne('SELECT COUNT(*) FROM pg_stat_subscription');
            $active = $active && is_numeric($logicalCount) && (int) $logicalCount === 0;
            $primarySystem = $primary->fetchOne('SELECT system_identifier FROM pg_control_system()');
            $replicaSystem = $replica->fetchOne('SELECT system_identifier FROM pg_control_system()');
            $sameSystem = is_numeric($primarySystem) && is_numeric($replicaSystem) && (string) $primarySystem === (string) $replicaSystem;
            $conninfo = $row['conninfo'] ?? null;
            $host = null;
            $port = null;
            if (is_string($conninfo)) {
                if (preg_match('/(?:^|\s)host=([^\s]+)/', $conninfo, $matches) === 1) {
                    $host = trim($matches[1], "\"'");
                }
                if (preg_match('/(?:^|\s)port=(\d+)/', $conninfo, $matches) === 1) {
                    $port = (int) $matches[1];
                }
            }
            $primaryHost = $primaryParams['host'] ?? null;
            $primaryPort = $primaryParams['port'] ?? null;
            $sameSource = is_string($host) && is_string($primaryHost) && strcasecmp($host, $primaryHost) === 0
                && is_int($port) && is_numeric($primaryPort) && $port === (int) $primaryPort;

            return ['active' => $active, 'same_source' => $sameSource && $sameSystem];
        }
        $rows = $replica->fetchAllAssociative('SHOW REPLICA STATUS');
        if (count($rows) !== 1) {
            return ['active' => false, 'same_source' => false];
        }
        $row = $rows[0];
        $io = $row['Replica_IO_Running'] ?? $row['Slave_IO_Running'] ?? null;
        $sql = $row['Replica_SQL_Running'] ?? $row['Slave_SQL_Running'] ?? null;
        $host = $row['Source_Host'] ?? $row['Master_Host'] ?? null;
        $port = $row['Source_Port'] ?? $row['Master_Port'] ?? null;
        $primaryHost = $primaryParams['host'] ?? null;
        $primaryPort = $primaryParams['port'] ?? null;
        $sameSource = is_string($host) && is_string($primaryHost) && strcasecmp($host, $primaryHost) === 0
            && is_numeric($port) && is_numeric($primaryPort) && (int) $port === (int) $primaryPort;
        $autoPosition = $row['Auto_Position'] ?? null;
        $primaryGtid = self::truthy($primary->fetchOne("SELECT CASE WHEN @@global.gtid_mode = 'ON' THEN 1 ELSE 0 END"));
        $ordered = self::truthy($replica->fetchOne('SELECT CASE WHEN @@global.replica_preserve_commit_order = 1 THEN 1 ELSE 0 END'));
        $filtersEmpty = true;
        foreach (['Replicate_Do_DB', 'Replicate_Ignore_DB', 'Replicate_Do_Table', 'Replicate_Ignore_Table', 'Replicate_Wild_Do_Table', 'Replicate_Wild_Ignore_Table', 'Replicate_Rewrite_DB'] as $key) {
            $value = $row[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $filtersEmpty = false;
            }
        }
        $sourceUuid = $row['Source_UUID'] ?? $row['Master_UUID'] ?? null;
        $primaryUuid = $primary->fetchOne('SELECT @@global.server_uuid');
        $sameUuid = is_string($sourceUuid) && is_string($primaryUuid) && strcasecmp($sourceUuid, $primaryUuid) === 0;
        $active = $io === 'Yes' && $sql === 'Yes' && ($autoPosition === 1 || $autoPosition === '1') && $primaryGtid && $ordered && $filtersEmpty;

        return ['active' => $active, 'same_source' => $sameSource && $sameUuid];
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
    /** 样本存活只使用单调时钟，避免系统时间回拨造成资格误判。 */
    private static function monotonicTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

}
