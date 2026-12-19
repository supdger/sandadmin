<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * 节点永久登记仓储。每个操作使用调用方专用的同一物理 DBAL 会话；
 * 行锁、时钟样本、条件写与提交都在这一会话内完成，不自动重连续用旧许可。
 */
class IdNodeRepository implements IdNodeStore
{
    private readonly IdNodeDialect $dialect;

    public function __construct(private readonly Connection $conn)
    {
        $this->dialect = IdNodeDialect::fromConnection($conn);
        // 会话时区固定 UTC：写入、比较与读回都不受部署地服务器时区影响。
        $this->conn->executeStatement($this->dialect === IdNodeDialect::Postgres ? "SET TIME ZONE 'UTC'" : "SET time_zone = '+00:00'");
    }

    public function readNode(int $nodeId): ?IdNodeRow
    {
        $row = $this->conn->fetchAssociative(
            'SELECT node_id, deployment_key, allocation_mode, owner_id, lease_token,'
            . ' lease_expire_time, heartbeat_time, reserved_until_time'
            . ' FROM sand_system_id_node WHERE node_id = :node_id',
            ['node_id' => $nodeId],
        );
        if ($row === false) {
            return null;
        }

        return $this->row($row);
    }

    /** @return array<int, IdNodeRow> */
    public function listRange(int $start, int $end): array
    {
        $rows = $this->conn->fetchAllAssociative(
            'SELECT node_id, deployment_key, allocation_mode, owner_id, lease_token,'
            . ' lease_expire_time, heartbeat_time, reserved_until_time'
            . ' FROM sand_system_id_node WHERE node_id BETWEEN :start AND :end ORDER BY node_id ASC',
            ['start' => $start, 'end' => $end],
        );
        $result = [];
        foreach ($rows as $row) {
            $node = $this->row($row);
            $result[$node->nodeId] = $node;
        }

        return $result;
    }

    public function acquire(IdNodeOccupy $occupy): IdNodeWrite
    {
        return $this->writeOccupy($occupy, false);
    }

    public function renew(IdNodeOccupy $occupy): IdNodeWrite
    {
        return $this->writeOccupy($occupy, true);
    }

    public function release(IdNodeOccupy $occupy): IdNodeWrite
    {
        $this->assertWritePrimary();
        $this->conn->beginTransaction();
        try {
            $row = $this->lockRow($occupy->nodeId);
            if (!$row instanceof IdNodeRow) {
                $this->conn->rollBack();

                return $this->writeResult(false);
            }
            $sample = $this->sampleClock();
            if (!$sample->envelopeValid()) {
                throw new IdNodeWriteException('主库时钟样本不满足发号预算', false);
            }
            [$sql, $params, $types] = $this->releaseSql($occupy, $row, $sample);
            $updated = $this->conn->executeStatement($sql, $params, $types);
            if ($updated !== 1) {
                $this->conn->rollBack();

                return new IdNodeWrite(false, $sample, $this->sessionIdentity(), $this->targetIdentity());
            }
            $this->conn->commit();

            return new IdNodeWrite(true, $sample, $this->sessionIdentity(), $this->targetIdentity());
        } catch (IdNodeWriteException $error) {
            $this->rollbackActive();
            throw $error;
        } catch (\Throwable $error) {
            $this->rollbackActive();
            throw new IdNodeWriteException('节点释放写入失败或提交结果不明', true, $error);
        }
    }

    public function registerRange(int $start, int $end, string $deploymentKey, string $allocationMode): void
    {
        $this->assertWritePrimary();
        if ($start < 0 || $end < $start || $end > SnowflakeGenerator::NODE_MAX) {
            throw new IdNodeWriteException('登记号段越界', false);
        }
        if (!in_array($allocationMode, ['fixed', 'lease'], true)) {
            throw new IdNodeWriteException('登记模式非法', false);
        }
        $this->conn->beginTransaction();
        try {
            $existing = $this->listRange($start, $end);
            $complete = count($existing) === ($end - $start + 1);
            $same = true;
            foreach ($existing as $row) {
                if ($row->deploymentKey !== $deploymentKey || $row->allocationMode !== $allocationMode) {
                    $same = false;
                    break;
                }
            }
            if ($existing !== [] && (!$complete || !$same)) {
                throw new IdNodeWriteException('登记号段与既有永久归属或模式冲突', false);
            }
            $outside = $this->conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_id_node WHERE deployment_key = :deployment_key'
                . ' AND (node_id < :start OR node_id > :end)',
                ['deployment_key' => $deploymentKey, 'start' => $start, 'end' => $end],
            );
            if (!is_numeric($outside) || (int) $outside > 0) {
                throw new IdNodeWriteException('同一部署键只允许一个完整登记号段', false);
            }
            if (!$complete) {
                $sample = $this->sampleClock();
                if (!$sample->envelopeValid()) {
                    throw new IdNodeWriteException('主库时钟样本不满足登记预算', false);
                }
                $time = $this->dialect->formatMs($sample->dbMs);
                for ($nodeId = $start; $nodeId <= $end; $nodeId++) {
                    if (isset($existing[$nodeId])) {
                        continue;
                    }
                    $this->conn->executeStatement(
                        'INSERT INTO sand_system_id_node'
                        . ' (node_id, deployment_key, allocation_mode, owner_id, lease_token, lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time, delete_time)'
                        . ' VALUES (:node_id, :deployment_key, :allocation_mode, NULL, NULL, NULL, NULL, NULL, :create_time, :update_time, NULL)',
                        [
                            'node_id' => $nodeId,
                            'deployment_key' => $deploymentKey,
                            'allocation_mode' => $allocationMode,
                            'create_time' => $time,
                            'update_time' => $time,
                        ],
                    );
                }
            }
            $this->conn->commit();
        } catch (IdNodeWriteException $error) {
            $this->rollbackActive();
            throw $error;
        } catch (\Throwable $error) {
            $this->rollbackActive();
            throw new IdNodeWriteException('节点号段登记失败或提交结果不明', true, $error);
        }
    }

    public function restoreRange(array $untilByNode, string $deploymentKey, string $allocationMode): void
    {
        $this->assertWritePrimary();
        $this->conn->beginTransaction();
        try {
            $sample = $this->sampleClock();
            $time = $this->dialect->formatMs($sample->dbMs);
            foreach ($untilByNode as $nodeId => $untilMs) {
                if ($nodeId < 0 || $nodeId > SnowflakeGenerator::NODE_MAX || ($untilMs !== null && $untilMs < SnowflakeGenerator::EPOCH_MS)) {
                    throw new IdNodeWriteException('恢复水位输入非法', false);
                }
                $row = $this->lockRow($nodeId);
                $until = $untilMs === null ? null : $this->dialect->formatMs($untilMs);
                if (!$row instanceof IdNodeRow) {
                    $this->conn->executeStatement(
                        'INSERT INTO sand_system_id_node'
                        . ' (node_id, deployment_key, allocation_mode, owner_id, lease_token, lease_expire_time, heartbeat_time, reserved_until_time, create_time, update_time, delete_time)'
                        . ' VALUES (:node_id, :deployment_key, :allocation_mode, NULL, NULL, NULL, NULL, :reserved_until_time, :create_time, :update_time, NULL)',
                        [
                            'node_id' => $nodeId,
                            'deployment_key' => $deploymentKey,
                            'allocation_mode' => $allocationMode,
                            'reserved_until_time' => $until,
                            'create_time' => $time,
                            'update_time' => $time,
                        ],
                    );
                    continue;
                }
                if ($row->deploymentKey !== $deploymentKey || $row->allocationMode !== $allocationMode) {
                    throw new IdNodeWriteException('恢复目标节点归属或模式与见证证据不一致', false);
                }
                if ($row->reservedUntilMs !== null && ($untilMs === null || $row->reservedUntilMs > $untilMs)) {
                    throw new IdNodeWriteException('业务库水位高于见证证据，保持冻结禁止覆盖', false);
                }
                $newUntil = $untilMs === null ? null : max($row->reservedUntilMs ?? 0, $untilMs);
                $this->conn->executeStatement(
                    'UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL, lease_expire_time = NULL,'
                    . ' heartbeat_time = NULL, reserved_until_time = :reserved_until_time, update_time = :update_time'
                    . ' WHERE node_id = :node_id',
                    [
                        'reserved_until_time' => $newUntil === null ? null : $this->dialect->formatMs($newUntil),
                        'update_time' => $time,
                        'node_id' => $nodeId,
                    ],
                );
            }
            $this->conn->commit();
        } catch (IdNodeWriteException $error) {
            $this->rollbackActive();
            throw $error;
        } catch (\Throwable $error) {
            $this->rollbackActive();
            throw new IdNodeWriteException('节点水位恢复失败或提交结果不明', true, $error);
        }
    }

    public function sampleClock(): IdClockSample
    {
        $wallBefore = self::wallMs();
        $monoBefore = self::monoMs();
        $value = $this->conn->fetchOne($this->dialect->nowSql());
        $monoAfter = self::monoMs();
        $wallAfter = self::wallMs();
        $dbMs = $this->dialect->parseMs($value);
        if ($dbMs === null) {
            throw new IdNodeWriteException('主库时钟样本为空', false);
        }

        return new IdClockSample($dbMs, $wallBefore, $wallAfter, $monoBefore, $monoAfter);
    }

    public function targetIdentity(): IdNodeTarget
    {
        $params = $this->conn->getParams();
        $host = $params['host'] ?? '';
        $port = $params['port'] ?? 0;
        if ($this->dialect === IdNodeDialect::Postgres) {
            $row = $this->conn->fetchAssociative(
                'SELECT system_identifier::text AS server_id, current_database() AS database_name,'
                . ' current_schema() AS schema_name FROM pg_control_system()',
            );
            if ($row === false) {
                throw new IdNodeWriteException('无法读取 PostgreSQL 物理目标身份', false);
            }
            $database = self::stringValue($row['database_name'] ?? null, 'database_name');
            $serverId = self::stringValue($row['server_id'] ?? null, 'server_id');
            // 契约把 PG 登记目标固定到 public；current_schema 只作会话未漂移的 sanity check。
            $schema = self::stringValue($row['schema_name'] ?? null, 'schema_name');
            if ($schema !== 'public') {
                throw new IdNodeWriteException('PostgreSQL 当前 schema 不是固定 public，登记目标不可信', false);
            }

            return new IdNodeTarget('postgres', $serverId, $database, 'public', $host, self::portValue($port));
        }
        $row = $this->conn->fetchAssociative('SELECT @@server_uuid AS server_id, DATABASE() AS database_name');
        if ($row === false) {
            throw new IdNodeWriteException('无法读取 MySQL 物理目标身份', false);
        }
        $database = self::stringValue($row['database_name'] ?? null, 'database_name');
        $serverId = self::stringValue($row['server_id'] ?? null, 'server_id');

        return new IdNodeTarget('mysql', $serverId, $database, $database, $host, self::portValue($port));
    }

    public function sessionIdentity(): string
    {
        $sql = $this->dialect === IdNodeDialect::Postgres
            ? 'SELECT pg_backend_pid()::text'
            : 'SELECT CONNECTION_ID()';
        $value = $this->conn->fetchOne($sql);

        return is_scalar($value) ? (string) $value : '';
    }

    public function isWritePrimary(): bool
    {
        try {
            if ($this->dialect === IdNodeDialect::Postgres) {
                $value = $this->conn->fetchOne('SELECT NOT pg_is_in_recovery()');

                return $value === true || $value === 't' || $value === '1' || $value === 1;
            }
            $row = $this->conn->fetchAssociative('SELECT @@global.read_only AS read_only, @@global.super_read_only AS super_read_only');

            return ($row['read_only'] ?? null) === 0 || ($row['read_only'] ?? null) === '0'
                ? (($row['super_read_only'] ?? null) === 0 || ($row['super_read_only'] ?? null) === '0')
                : false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 给当前物理会话设置数据库侧执行与锁等待上限，并读回核对。
     * MySQL 的 max_execution_time 只覆盖 SELECT；写入等待由 lock/innodb lock 超时补足。
     */
    public function enforceSessionTimeouts(int $timeoutMs): bool
    {
        if ($timeoutMs < 100 || $timeoutMs > 10_000) {
            throw new IdNodeWriteException('登记库超时预算必须在 100..10000 毫秒内', false);
        }
        $timeoutSeconds = max(1, (int) ceil($timeoutMs / 1000));
        try {
            if ($this->dialect === IdNodeDialect::Postgres) {
                $this->conn->executeStatement('SET statement_timeout = ' . $timeoutMs);
                $this->conn->executeStatement('SET lock_timeout = ' . $timeoutMs);
                $statement = $this->conn->fetchOne("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'");
                $lock = $this->conn->fetchOne("SELECT setting FROM pg_settings WHERE name = 'lock_timeout'");

                return is_numeric($statement) && (int) $statement === $timeoutMs
                    && is_numeric($lock) && (int) $lock === $timeoutMs;
            }
            $this->conn->executeStatement('SET SESSION max_execution_time = ' . $timeoutMs);
            $this->conn->executeStatement('SET SESSION lock_wait_timeout = ' . $timeoutSeconds);
            $this->conn->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $timeoutSeconds);
            $row = $this->conn->fetchAssociative('SELECT @@SESSION.max_execution_time AS statement_ms, @@SESSION.lock_wait_timeout AS lock_seconds, @@SESSION.innodb_lock_wait_timeout AS innodb_seconds');
            if (!is_array($row)) {
                return false;
            }

            return is_numeric($row['statement_ms'] ?? null) && (int) $row['statement_ms'] === $timeoutMs
                && is_numeric($row['lock_seconds'] ?? null) && (int) $row['lock_seconds'] === $timeoutSeconds
                && is_numeric($row['innodb_seconds'] ?? null) && (int) $row['innodb_seconds'] === $timeoutSeconds;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 服务端证书校验由 DSN/driver 完成；这里再确认当前物理会话确实启用 TLS。 */
    public function tlsVerified(): bool
    {
        try {
            if ($this->dialect === IdNodeDialect::Postgres) {
                $value = $this->conn->fetchOne('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()');

                return $value === true || $value === 't' || $value === '1' || $value === 1;
            }
            $row = $this->conn->fetchAssociative("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            $cipher = is_array($row) ? ($row['Value'] ?? null) : null;

            return is_string($cipher) && $cipher !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    public function migrationApplied(string $version): bool
    {
        if (preg_match('/^\d{4}$/', $version) !== 1) {
            return false;
        }
        try {
            $row = $this->conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_schema_migration'
                . " WHERE namespace = 'host' AND version = :version AND direction = 'up' AND status = 'applied'",
                ['version' => $version],
            );

            return is_numeric($row) && (int) $row === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function assertWritePrimary(): void
    {
        if (!$this->isWritePrimary()) {
            throw new IdNodeWriteException('当前连接无法证实为权威写主', false);
        }
    }

    private function writeOccupy(IdNodeOccupy $occupy, bool $renew): IdNodeWrite
    {
        $this->conn->beginTransaction();
        try {
            $row = $this->lockRow($occupy->nodeId);
            if (!$row instanceof IdNodeRow) {
                $this->conn->rollBack();

                return $this->writeResult(false);
            }
            $sample = $this->sampleClock();
            if (!$sample->envelopeValid()) {
                throw new IdNodeWriteException('主库时钟样本不满足发号预算', false);
            }
            $this->assertWritePrimary();
            $expireMs = $sample->dbMs + SnowflakeConfig::LEASE_TTL_MS;
            [$sql, $params, $types] = $renew
                ? $this->renewSql($occupy, $row, $sample, $expireMs)
                : $this->acquireSql($occupy, $row, $sample, $expireMs);
            $updated = $this->conn->executeStatement($sql, $params, $types);
            if ($updated !== 1) {
                $this->conn->rollBack();

                return new IdNodeWrite(false, $sample, $this->sessionIdentity(), $this->targetIdentity());
            }
            $this->conn->commit();

            return new IdNodeWrite(true, $sample, $this->sessionIdentity(), $this->targetIdentity());
        } catch (IdNodeWriteException $error) {
            $this->rollbackActive();
            throw $error;
        } catch (\Throwable $error) {
            $this->rollbackActive();
            throw new IdNodeWriteException('节点占用写入失败或提交结果不明', true, $error);
        }
    }

    /** @return array{0:string,1:array<string,mixed>,2:array<string,ParameterType>} */
    private function acquireSql(IdNodeOccupy $occupy, IdNodeRow $row, IdClockSample $sample, int $expireMs): array
    {
        [$where, $params, $types] = $this->snapshotWhere($occupy, $row, $sample, 'acquire');
        $sql = 'UPDATE sand_system_id_node SET owner_id = :owner_id, lease_token = :lease_token,'
            . ' lease_expire_time = :lease_expire_time, heartbeat_time = :heartbeat_time,'
            . ' reserved_until_time = :reserved_until_time, update_time = :update_time WHERE ' . $where;
        $params['owner_id'] = $occupy->ownerId;
        $params['lease_token'] = $occupy->token;
        $params['lease_expire_time'] = $this->dialect->formatMs($expireMs);
        $params['heartbeat_time'] = $this->dialect->formatMs($sample->dbMs);
        $params['reserved_until_time'] = $this->dialect->formatMs($occupy->newUntilMs);
        $params['update_time'] = $params['heartbeat_time'];
        $types['lease_token'] = ParameterType::BINARY;

        return [$sql, $params, $types];
    }

    /** @return array{0:string,1:array<string,mixed>,2:array<string,ParameterType>} */
    private function renewSql(IdNodeOccupy $occupy, IdNodeRow $row, IdClockSample $sample, int $expireMs): array
    {
        [$where, $params, $types] = $this->snapshotWhere($occupy, $row, $sample, 'renew');
        $sql = 'UPDATE sand_system_id_node SET lease_expire_time = :lease_expire_time,'
            . ' heartbeat_time = :heartbeat_time, reserved_until_time = :reserved_until_time, update_time = :update_time WHERE ' . $where;
        $params['lease_expire_time'] = $this->dialect->formatMs($expireMs);
        $params['heartbeat_time'] = $this->dialect->formatMs($sample->dbMs);
        $params['reserved_until_time'] = $this->dialect->formatMs($occupy->newUntilMs);
        $params['update_time'] = $params['heartbeat_time'];

        return [$sql, $params, $types];
    }

    /** @return array{0:string,1:array<string,mixed>,2:array<string,ParameterType>} */
    private function releaseSql(IdNodeOccupy $occupy, IdNodeRow $row, IdClockSample $sample): array
    {
        [$where, $params, $types] = $this->snapshotWhere($occupy, $row, $sample, 'release');
        $sql = 'UPDATE sand_system_id_node SET owner_id = NULL, lease_token = NULL, lease_expire_time = NULL,'
            . ' heartbeat_time = NULL, update_time = :update_time WHERE ' . $where;
        $params['update_time'] = $this->dialect->formatMs($sample->dbMs);

        return [$sql, $params, $types];
    }

    /**
     * 条件写把锁后快照重新放进 WHERE：行锁防并发只是第一层，条件等值防错误调用与旧令牌。
     *
     * @return array{0:string,1:array<string,mixed>,2:array<string,ParameterType>}
     */
    private function snapshotWhere(IdNodeOccupy $occupy, IdNodeRow $row, IdClockSample $sample, string $operation): array
    {
        $parts = [
            'node_id = :where_node_id',
            'deployment_key = :where_deployment_key',
            'allocation_mode = :where_allocation_mode',
            'delete_time IS NULL',
        ];
        /** @var array<string, mixed> $params */
        $params = [
            'where_node_id' => $row->nodeId,
            'where_deployment_key' => $row->deploymentKey,
            'where_allocation_mode' => $row->allocationMode,
        ];
        /** @var array<string, ParameterType> $types */
        $types = [];
        if ($operation === 'acquire') {
            // 领取时把锁后读到的旧占用原样放入条件；行锁之外仍保留数据库层面的快照判定。
            $this->nullableCondition($parts, $params, $types, 'owner_id', $row->ownerId, ParameterType::STRING);
            $this->nullableCondition($parts, $params, $types, 'lease_token', $row->leaseToken, ParameterType::BINARY);
            $this->nullableCondition($parts, $params, $types, 'lease_expire_time', $row->leaseExpireMs === null ? null : $this->dialect->formatMs($row->leaseExpireMs), ParameterType::STRING);
            $parts[] = '(owner_id IS NULL OR lease_expire_time <= :where_db_now)';
            $params['where_db_now'] = $this->dialect->formatMs($sample->dbMs);
        } else {
            // 续租与释放只承认本次 owner/token；旧令牌即使读过同一行也影响零行。
            $this->nullableCondition($parts, $params, $types, 'owner_id', $occupy->ownerId, ParameterType::STRING);
            $this->nullableCondition($parts, $params, $types, 'lease_token', $occupy->token, ParameterType::BINARY);
            $parts[] = 'owner_id IS NOT NULL';
            $margin = $operation === 'renew' ? SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS : 0;
            $parts[] = 'lease_expire_time > :where_db_now';
            $params['where_db_now'] = $this->dialect->formatMs($sample->dbMs + $margin);
        }
        $this->nullableCondition(
            $parts,
            $params,
            $types,
            'reserved_until_time',
            $occupy->expectedUntilMs === null ? null : $this->dialect->formatMs($occupy->expectedUntilMs),
            ParameterType::STRING,
        );

        return [implode(' AND ', $parts), $params, $types];
    }

    /** @param list<string> $parts
     * @param array<string, mixed> $params
     * @param array<string, ParameterType> $types
     */
    private function nullableCondition(array &$parts, array &$params, array &$types, string $column, mixed $value, ParameterType $type): void
    {
        $name = 'where_' . $column;
        if ($value === null) {
            $parts[] = $column . ' IS NULL';

            return;
        }
        $parts[] = $column . ' = :' . $name;
        $params[$name] = $value;
        $types[$name] = $type;
    }

    private function lockRow(int $nodeId): ?IdNodeRow
    {
        $row = $this->conn->fetchAssociative($this->dialect->lockRowSql(), ['node_id' => $nodeId]);
        if ($row === false) {
            return null;
        }

        return $this->row($row);
    }

    /** @param array<string,mixed> $row */
    private function row(array $row): IdNodeRow
    {
        $token = $this->dialect->binaryString($row['lease_token'] ?? null);
        if ($token !== null && strlen($token) !== 32) {
            throw new IdNodeWriteException('节点令牌长度不是 32 字节，登记形状不可信', false);
        }

        $nodeId = self::intValue($row['node_id'] ?? null, 'node_id');
        if ($nodeId < 0 || $nodeId > SnowflakeGenerator::NODE_MAX) {
            throw new IdNodeWriteException('节点号越界，登记形状不可信', false);
        }
        $deploymentKey = self::stringValue($row['deployment_key'] ?? null, 'deployment_key');
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $deploymentKey) !== 1) {
            throw new IdNodeWriteException('节点部署键格式不可信', false);
        }
        $allocationMode = self::stringValue($row['allocation_mode'] ?? null, 'allocation_mode');
        if (!in_array($allocationMode, ['fixed', 'lease'], true)) {
            throw new IdNodeWriteException('节点分配模式未知，登记形状不可信', false);
        }
        $owner = $row['owner_id'] ?? null;
        if ($owner !== null) {
            $owner = self::stringValue($owner, 'owner_id');
            if (preg_match('/^[0-9a-f]{32}$/', $owner) !== 1) {
                throw new IdNodeWriteException('节点 owner_id 格式不可信', false);
            }
        }

        return new IdNodeRow(
            $nodeId,
            $deploymentKey,
            $allocationMode,
            $owner,
            $token,
            $this->dialect->parseMs($row['lease_expire_time'] ?? null),
            $this->dialect->parseMs($row['heartbeat_time'] ?? null),
            $this->dialect->parseMs($row['reserved_until_time'] ?? null),
        );
    }

    private function writeResult(bool $updated): IdNodeWrite
    {
        return new IdNodeWrite($updated, $this->sampleClock(), $this->sessionIdentity(), $this->targetIdentity());
    }

    private static function stringValue(mixed $value, string $field): string
    {
        if (!is_string($value) || $value === '') {
            throw new IdNodeWriteException('节点登记字段 ' . $field . ' 形状不可信', false);
        }

        return $value;
    }

    private static function intValue(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new IdNodeWriteException('节点登记字段 ' . $field . ' 形状不可信', false);
    }

    private static function portValue(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1 && (int) $value > 0) {
            return (int) $value;
        }

        return 0;
    }

    private function rollbackActive(): void
    {
        try {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } catch (\Throwable) {
            // 连接已坏时回滚失败不改变「本次写入结果不明」的事实。
        }
    }

    private static function wallMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private static function monoMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }
}
