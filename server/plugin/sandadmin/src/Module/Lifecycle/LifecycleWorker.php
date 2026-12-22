<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Org\OrgSql;

/**
 * 独立生命周期执行 Worker（Webman 自定义进程）。
 * 网页只负责登记 queued 申请，本进程周期性认领并先复核申请人账户状态、
 * 超管资格与撤权状态，再交由统一执行器完成业务操作并回写结果。
 */
final class LifecycleWorker
{
    private const DEFAULT_POLL_SECONDS = 2.0;

    private bool $draining = false;

    private string $executorId;

    public function __construct(
        private readonly ?Connection $connection = null,
        private readonly ?LifecycleHandler $handler = null,
        ?string $executorId = null,
    ) {
        $this->executorId = $executorId ?? ('lifecycle-worker-' . (getmypid() ?: 1));
    }

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(\Workerman\Timer::class)) {
            throw new \RuntimeException('LifecycleWorker requires Workerman\\Timer');
        }
        \Workerman\Timer::add(
            self::DEFAULT_POLL_SECONDS,
            function (): void {
                $this->tick();
            },
        );
    }

    public function onWorkerReload(object $worker): void
    {
        $this->drain();
    }

    public function onWorkerStop(object $worker): void
    {
        $this->drain();
    }

    /**
     * 执行单个认领周期；返回已处理的申请摘要，无待处理申请时返回 null。
     *
     * @return array{id: int, state: string, error_code: ?string}|null
     */
    public function tick(): ?array
    {
        if ($this->draining) {
            return null;
        }
        $connection = $this->resolveConnection();
        if ($connection === null) {
            return null;
        }
        $row = $this->claimNext($connection);
        if ($row === null) {
            return null;
        }
        $rowId = OrgSql::int($row['id'] ?? 0);
        $actorId = OrgSql::int($row['requested_by'] ?? 0);
        $expectedVersion = self::parseExpectedAuthzVersion($row['authz_version'] ?? null, $row['stage_key'] ?? null, $row['items'] ?? null);

        if (!$this->isActorAuthorized($connection, $actorId, $expectedVersion)) {
            $this->markCancelled(
                $connection,
                $rowId,
                ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
                ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN),
            );

            return ['id' => $rowId, 'state' => 'cancelled', 'error_code' => ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN];
        }

        if ($this->handler === null) {
            $this->markFailed(
                $connection,
                $rowId,
                ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE,
                ErrorText::forCode(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE),
                true,
            );

            return ['id' => $rowId, 'state' => 'failed', 'error_code' => ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE];
        }

        try {
            $result = $this->handler->execute($row);
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 执行异常 ' . $error::class . ': ' . $error->getMessage());
            $this->markFailed(
                $connection,
                $rowId,
                ErrorCodeRegistry::INTERNAL_ERROR,
                ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR),
                true,
            );

            return ['id' => $rowId, 'state' => 'failed', 'error_code' => ErrorCodeRegistry::INTERNAL_ERROR];
        }

        if ($result['ok']) {
            $this->markSucceeded($connection, $rowId, $result['stage']);

            return ['id' => $rowId, 'state' => 'succeeded', 'error_code' => null];
        }

        $code = $result['error_code'] ?? ErrorCodeRegistry::INTERNAL_ERROR;
        $message = $result['error_message'] ?? ErrorText::forCode($code);
        $this->markFailed($connection, $rowId, $code, $message, $result['rolled_back']);

        return ['id' => $rowId, 'state' => 'failed', 'error_code' => $code];
    }

    /** @return array<string, mixed>|null */
    private function claimNext(Connection $connection): ?array
    {
        $row = $connection->fetchAssociative(
            'SELECT id, public_id, kind, target_code, from_version, to_version, source,'
            . ' package_file_id, package_sha256, purge_data, items, state, stage, stage_key,'
            . ' authz_version, progress, requested_by, request_id'
            . ' FROM sand_system_lifecycle_request'
            . ' WHERE state = \'queued\''
            . ' ORDER BY id ASC LIMIT 1',
        );
        if (!is_array($row)) {
            return null;
        }
        $rowId = OrgSql::int($row['id'] ?? 0);
        if ($rowId < 1) {
            return null;
        }
        $affected = $connection->executeStatement(
            'UPDATE sand_system_lifecycle_request'
            . ' SET state = \'running\', executor_id = :executor_id,'
            . ' start_time = COALESCE(start_time, CURRENT_TIMESTAMP),'
            . ' heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND state = \'queued\'',
            ['executor_id' => $this->executorId, 'id' => $rowId],
        );
        if ((int) $affected !== 1) {
            return null;
        }
        $row['state'] = 'running';
        $row['executor_id'] = $this->executorId;

        return $row;
    }

    /** 认领后执行前复核申请人是否仍有效、仍为超管且未被撤权。 */
    private function isActorAuthorized(Connection $connection, int $actorId, ?int $expectedVersion): bool
    {
        if ($actorId < 1) {
            return false;
        }
        $user = $connection->fetchAssociative(
            'SELECT status, is_super, authz_version'
            . ' FROM sand_system_user'
            . ' WHERE id = :user_id AND status = 1 AND delete_time IS NULL'
            . ' LIMIT 1',
            ['user_id' => $actorId],
        );
        if (!is_array($user)) {
            return false;
        }
        if (!self::truthy($user['is_super'] ?? null)) {
            return false;
        }
        if ($expectedVersion !== null && OrgSql::int($user['authz_version'] ?? 0) !== $expectedVersion) {
            return false;
        }

        return true;
    }

    private function markSucceeded(Connection $connection, int $rowId, string $stage): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_lifecycle_request'
            . ' SET state = \'succeeded\', stage = :stage, progress = 100,'
            . ' finish_time = CURRENT_TIMESTAMP, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id',
            ['stage' => mb_substr($stage, 0, 32), 'id' => $rowId],
        );
    }

    private function markFailed(Connection $connection, int $rowId, string $code, string $message, bool $rolledBack): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_lifecycle_request'
            . ' SET state = \'failed\', rolled_back = (:rolled_back <> 0),'
            . ' error_code = :error_code, error_message = :error_message,'
            . ' finish_time = CURRENT_TIMESTAMP, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id',
            [
                'rolled_back' => $rolledBack ? 1 : 0,
                'error_code' => $code,
                'error_message' => mb_substr($message, 0, 480),
                'id' => $rowId,
            ],
        );
    }

    private function markCancelled(Connection $connection, int $rowId, string $code, string $message): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_lifecycle_request'
            . ' SET state = \'cancelled\', rolled_back = (:rolled_back <> 0),'
            . ' error_code = :error_code, error_message = :error_message,'
            . ' finish_time = CURRENT_TIMESTAMP, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id',
            [
                'rolled_back' => 1,
                'error_code' => $code,
                'error_message' => mb_substr($message, 0, 480),
                'id' => $rowId,
            ],
        );
    }

    private function resolveConnection(): ?Connection
    {
        if ($this->connection instanceof Connection) {
            return $this->connection;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();

            return $registry instanceof ConnectionRegistry ? $registry->host() : null;
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 连接获取失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    private function drain(): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->assertNoTransaction();
            $database?->close();
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 退出清理异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    private static function parseExpectedAuthzVersion(mixed $storedVersion, mixed $stageKey, mixed $rawItems): ?int
    {
        $version = OrgSql::int($storedVersion);
        if ($version > 0) {
            return $version;
        }
        // 兼容 N09 初版短暂写入的 authz:<version> 标记；新申请统一写 authz_version 列。
        if (is_string($stageKey) && preg_match('/\Aauthz:([1-9][0-9]*)\z/', $stageKey, $matches) === 1) {
            return (int) $matches[1];
        }
        if (is_string($rawItems) && $rawItems !== '') {
            $decoded = json_decode($rawItems, true);
            if (is_array($decoded) && isset($decoded[0]) && is_array($decoded[0])) {
                $ver = $decoded[0]['authz_version'] ?? null;
                if (is_int($ver) && $ver > 0) {
                    return $ver;
                }
            }
        }

        return null;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
