<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * sand_system_lifecycle_request 权威单飞门禁。
 * 幂等命中只回读原申请；首次登记、并发冲突、fence 绑定与终态提交都由数据库唯一约束和条件写裁决。
 */
final class DatabaseFlightGate implements SingleFlightGateInterface
{
    private readonly LockDialect $dialect;

    public function __construct(private readonly Connection $conn)
    {
        $this->dialect = LockDialect::fromConnection($conn);
    }

    public function claim(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
        string $kind = 'system_upgrade',
        string $targetCode = 'host',
        ?int $packageFileId = null,
        array $details = [],
    ): SingleFlightTicket {
        $ticket = new SingleFlightTicket($requestId, $requestHash, $source, $actorRef, false, $kind, $targetCode);
        $this->assertInsertable($ticket, $packageFileId, $details);

        $existing = $this->findByRequestId($requestId);
        if ($existing instanceof SingleFlightTicket) {
            return $this->idempotentTicket($existing, $requestHash);
        }

        try {
            $this->insertTicket($ticket, $packageFileId, $details);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findByRequestId($requestId);
            if ($existing instanceof SingleFlightTicket) {
                return $this->idempotentTicket($existing, $requestHash);
            }

            throw new LockUnavailable('single_flight_busy', '已有活动生命周期申请，不排队');
        }

        return $ticket;
    }

    public function discardUnboundClaim(SingleFlightTicket $ticket): void
    {
        try {
            $this->conn->executeStatement(
                'DELETE FROM sand_system_lifecycle_request'
                . ' WHERE request_id = :request_id AND request_hash = :request_hash AND target_code = :target_code'
                . ' AND state = :queued_state AND fence_token IS NULL AND executor_id IS NULL',
                [
                    'request_id' => $ticket->requestId,
                    'request_hash' => $ticket->requestHash,
                    'target_code' => $ticket->targetCode,
                    'queued_state' => 'queued',
                ],
            );
        } catch (\Throwable $error) {
            throw new LockUnavailable('compensation_failed', '未绑定申请单补偿删除失败：' . $ticket->requestId, $error);
        }
    }

    public function bindFence(
        SingleFlightTicket $ticket,
        int $fenceToken,
        string $executorId,
        ?Connection $transaction = null,
    ): void {
        if ($fenceToken <= 0) {
            throw new \InvalidArgumentException('fenceToken 必须为正整数');
        }
        if ($executorId === '' || strlen($executorId) > 128) {
            throw new \InvalidArgumentException('executorId 不能为空且不能超过 128 字符');
        }
        $conn = $transaction ?? $this->conn;
        if (!$conn->isTransactionActive()) {
            throw new LockUnavailable('transaction_inactive', 'fence 绑定必须位于租约授予事务内');
        }
        $now = $this->dialect->nowExpression();
        $affectedRows = $conn->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = :running_state, executor_id = :executor_id,'
            . ' fence_token = :fence_token, attempt_no = attempt_no + 1,'
            . ' start_time = COALESCE(start_time, ' . $now . '), heartbeat_time = ' . $now
            . ' WHERE request_id = :request_id AND request_hash = :request_hash AND target_code = :target_code'
            . ' AND state IN (\'queued\', \'running\')'
            . ' AND (fence_token IS NULL OR fence_token <= :fence_floor)',
            [
                'running_state' => 'running',
                'executor_id' => $executorId,
                'fence_token' => $fenceToken,
                'fence_floor' => $fenceToken,
                'request_id' => $ticket->requestId,
                'request_hash' => $ticket->requestHash,
                'target_code' => $ticket->targetCode,
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable(
                'fence_mismatch',
                '申请单、目标或 fence 条件不匹配，执行租约绑定已随授予事务回滚：' . $ticket->requestId,
            );
        }
    }

    public function assertOpenIntent(
        SingleFlightTicket $ticket,
        int $fenceToken,
        ?Connection $transaction = null,
    ): void {
        $conn = $transaction ?? $this->conn;
        if (!$conn->isTransactionActive()) {
            throw new LockUnavailable('transaction_inactive', '开放迁移意图必须在主库活跃事务内复核');
        }
        $row = $conn->executeQuery(
            'SELECT request_hash, target_code, state, fence_token FROM sand_system_lifecycle_request'
            . ' WHERE request_id = :request_id FOR UPDATE',
            ['request_id' => $ticket->requestId],
        )->fetchAssociative();
        if (!is_array($row)) {
            throw new LockUnavailable('open_intent_missing', '开放迁移意图缺失：' . $ticket->requestId);
        }

        $storedHash = is_string($row['request_hash'] ?? null) ? rtrim($row['request_hash']) : '';
        $storedFence = $row['fence_token'] ?? null;
        $fenceMatches = (is_int($storedFence) || (is_string($storedFence) && ctype_digit($storedFence)))
            && (int) $storedFence === $fenceToken;
        if (
            !hash_equals($storedHash, $ticket->requestHash)
            || $row['target_code'] !== $ticket->targetCode
            || $row['state'] !== 'running'
            || !$fenceMatches
        ) {
            throw new LockUnavailable(
                'open_intent_invalid',
                '开放迁移意图未同时绑定原申请单、目标与当前 fence，禁止继续 DDL',
            );
        }
    }

    public function settle(
        SingleFlightTicket $ticket,
        int $fenceToken,
        string $targetState,
        ?Connection $transaction = null,
    ): void {
        if (!in_array($targetState, ['succeeded', 'failed', 'cancelled'], true)) {
            throw new \InvalidArgumentException('生命周期终态只允许 succeeded/failed/cancelled');
        }
        $conn = $transaction ?? $this->conn;
        if (!$conn->isTransactionActive()) {
            throw new LockUnavailable('transaction_inactive', '终态提交必须位于租约保护事务内');
        }
        $now = $this->dialect->nowExpression();
        $progressSql = $targetState === 'succeeded' ? '100' : 'progress';
        $affectedRows = $conn->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = :target_state, progress = ' . $progressSql
            . ', finish_time = ' . $now
            . ' WHERE request_id = :request_id AND request_hash = :request_hash'
            . ' AND fence_token = :fence_token AND state = :running_state',
            [
                'target_state' => $targetState,
                'request_id' => $ticket->requestId,
                'request_hash' => $ticket->requestHash,
                'fence_token' => $fenceToken,
                'running_state' => 'running',
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('fence_mismatch', '终态提交的申请单/fence 条件不匹配，事务已回滚');
        }
    }

    public function activeTicket(): ?SingleFlightTicket
    {
        $row = $this->conn->executeQuery(
            'SELECT request_id, request_hash, source, actor_ref, kind, target_code, state, executor_id, fence_token'
            . ' FROM sand_system_lifecycle_request'
            . ' WHERE state IN (\'queued\', \'running\') ORDER BY create_time, id LIMIT 1',
        )->fetchAssociative();

        return is_array($row) ? $this->ticketFromRow($row, true) : null;
    }

    /** @param array<string, mixed> $details */
    private function assertInsertable(SingleFlightTicket $ticket, ?int $packageFileId, array $details): void
    {
        if (strlen($ticket->requestHash) !== 64 || !ctype_xdigit($ticket->requestHash)) {
            throw new \InvalidArgumentException('requestHash 必须是 64 位十六进制 SHA-256 摘要');
        }
        foreach (['from_version', 'to_version', 'items', 'executor_id', 'stage', 'previous_release_id'] as $field) {
            if (array_key_exists($field, $details) && $details[$field] !== null && !is_string($details[$field])) {
                throw new \InvalidArgumentException('生命周期申请明细字段必须是字符串或 null：' . $field);
            }
        }
        if (array_key_exists('purge_data', $details) && !is_bool($details['purge_data'])) {
            throw new \InvalidArgumentException('生命周期申请 purge_data 必须是布尔值');
        }
        if (array_key_exists('requested_by', $details) && $details['requested_by'] !== null && !is_int($details['requested_by'])) {
            throw new \InvalidArgumentException('生命周期申请 requested_by 必须是整数或 null');
        }
        $executorId = $details['executor_id'] ?? null;
        if (is_string($executorId) && strlen($executorId) > 128) {
            throw new \InvalidArgumentException('生命周期申请 executor_id 不能超过 128 字符');
        }
        $previousReleaseId = $details['previous_release_id'] ?? null;
        if (is_string($previousReleaseId) && strlen($previousReleaseId) > 64) {
            throw new \InvalidArgumentException('生命周期申请 previous_release_id 不能超过 64 字符');
        }
        $stage = $details['stage'] ?? null;
        if (is_string($stage) && strlen($stage) > 32) {
            throw new \InvalidArgumentException('生命周期申请 stage 不能超过 32 字符');
        }
        if ($ticket->kind === 'plugin_upgrade_batch' && !is_string($details['items'] ?? null)) {
            throw new \InvalidArgumentException('批量申请必须携带 items 创建，单飞门禁不伪造批量明细');
        }
        if ($ticket->kind !== 'plugin_upgrade_batch' && array_key_exists('items', $details) && $details['items'] !== null) {
            throw new \InvalidArgumentException('非批量申请禁止携带 items');
        }
        if ($ticket->kind !== 'system_upgrade' && $ticket->targetCode === 'host') {
            throw new \InvalidArgumentException('插件生命周期申请必须使用插件 targetCode');
        }
        if ($ticket->source === 'upload' && ($packageFileId === null || $packageFileId <= 0)) {
            throw new \InvalidArgumentException('upload 来源申请必须绑定有效 packageFileId');
        }
    }

    /** @param array<string, mixed> $details */
    private function insertTicket(SingleFlightTicket $ticket, ?int $packageFileId, array $details): void
    {
        $actorType = in_array($ticket->source, ['cli', 'deployment'], true) ? $ticket->source : 'user';
        $itemsSql = $this->dialect === LockDialect::Postgres ? 'CAST(:items AS jsonb)' : ':items';
        $executorId = $details['executor_id'] ?? null;
        $executorId = is_string($executorId) ? $executorId : null;
        $stage = $details['stage'] ?? null;
        $stage = is_string($stage) ? $stage : '排队中';
        $params = [
            'kind' => $ticket->kind,
            'target_code' => $ticket->targetCode,
            'from_version' => $details['from_version'] ?? null,
            'to_version' => $details['to_version'] ?? null,
            'source' => $ticket->source,
            'package_file_id' => $packageFileId,
            'purge_data' => $details['purge_data'] ?? false,
            'items' => $details['items'] ?? null,
            'previous_release_id' => $details['previous_release_id'] ?? null,
            'state' => 'queued',
            'stage' => $stage,
            'requested_by' => $details['requested_by'] ?? null,
            'request_id' => $ticket->requestId,
            'executor_id' => $executorId,
            'actor_type' => $actorType,
            'actor_ref' => $ticket->actorRef,
            'request_hash' => $ticket->requestHash,
        ];
        $idColumn = '';
        $idValue = '';
        $idPolicy = LegacyIdPolicy::current();
        if ($idPolicy->useExplicitId(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, 'Sandadmin\\Infra\\Lock\\DatabaseFlightGate::insertTicket')) {
            $params['id'] = $idPolicy->nextFor(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, 'Sandadmin\\Infra\\Lock\\DatabaseFlightGate::insertTicket');
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $this->conn->executeStatement(
            'INSERT INTO sand_system_lifecycle_request ('
            . $idColumn . 'kind, target_code, from_version, to_version, source, package_file_id, purge_data, items,'
            . ' previous_release_id, state, stage, progress, requested_by, request_id, executor_id, actor_type, actor_ref, request_hash'
            . ') VALUES ('
            . $idValue . ':kind, :target_code, :from_version, :to_version, :source, :package_file_id, :purge_data, '
            . $itemsSql . ', :previous_release_id, :state, :stage, 0, :requested_by, :request_id, :executor_id,'
            . ' :actor_type, :actor_ref, :request_hash'
            . ')',
            $params,
            ['purge_data' => ParameterType::BOOLEAN],
        );
    }

    private function idempotentTicket(SingleFlightTicket $existing, string $requestHash): SingleFlightTicket
    {
        if (!hash_equals($existing->requestHash, $requestHash)) {
            throw new LockUnavailable('idempotency_conflict', '同 requestId 请求摘要不一致');
        }

        return $existing;
    }

    private function findByRequestId(string $requestId): ?SingleFlightTicket
    {
        $row = $this->conn->executeQuery(
            'SELECT request_id, request_hash, source, actor_ref, kind, target_code, state, executor_id, fence_token'
            . ' FROM sand_system_lifecycle_request WHERE request_id = :request_id',
            ['request_id' => $requestId],
        )->fetchAssociative();

        return is_array($row) ? $this->ticketFromRow($row, true) : null;
    }

    /** @param array<string, mixed> $row */
    private function ticketFromRow(array $row, bool $idempotentHit): SingleFlightTicket
    {
        foreach (['request_id', 'source', 'kind', 'target_code', 'state'] as $field) {
            if (!is_string($row[$field] ?? null) || $row[$field] === '') {
                throw new LockUnavailable('grant_unknown', '生命周期申请行缺少必需字段：' . $field);
            }
        }
        $hash = is_string($row['request_hash'] ?? null) ? rtrim($row['request_hash']) : '';
        if ($hash === '') {
            throw new LockUnavailable('idempotency_conflict', '生命周期申请缺少 request_hash，无法证明幂等同体');
        }
        $actorRef = is_string($row['actor_ref'] ?? null) && $row['actor_ref'] !== '' ? $row['actor_ref'] : 'legacy';
        $executorId = is_string($row['executor_id'] ?? null) && $row['executor_id'] !== '' ? $row['executor_id'] : null;
        $fenceRaw = $row['fence_token'] ?? null;
        $fenceToken = (is_int($fenceRaw) || (is_string($fenceRaw) && ctype_digit($fenceRaw))) ? (int) $fenceRaw : null;

        return new SingleFlightTicket(
            $row['request_id'],
            $hash,
            $row['source'],
            $actorRef,
            $idempotentHit,
            $row['kind'],
            $row['target_code'],
            $row['state'],
            $executorId,
            $fenceToken,
        );
    }
}
