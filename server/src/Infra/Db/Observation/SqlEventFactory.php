<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Sandadmin\Infra\Log\RequestScope;

/** 统一组装 SQL 观测事件：上下文字段在这里定型，避免 DBAL 与 PDO 接缝各自解释。 */
final class SqlEventFactory
{
    public static function create(
        string $connectionName,
        string $sql,
        int $started,
        SqlOutcome $outcome,
        RequestScope $scope,
    ): SqlEvent {
        $fields = $scope->fields();
        $requestId = $fields['request_id'] ?? null;
        $taskId = $fields['task_id'] ?? null;
        $attempt = $fields['attempt'] ?? null;

        return new SqlEvent(
            connectionName: $connectionName,
            operation: SqlFingerprint::operation($sql),
            fingerprint: SqlFingerprint::fingerprint($sql),
            durationMs: (hrtime(true) - $started) / 1_000_000,
            outcome: $outcome,
            requestId: is_string($requestId) ? $requestId : null,
            taskId: is_string($taskId) ? $taskId : null,
            attempt: is_int($attempt) ? $attempt : null,
        );
    }
}
