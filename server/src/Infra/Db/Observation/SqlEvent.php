<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

/** 一次 SQL 执行的脱敏观测事件；只允许连接名、指纹、耗时、结果与执行单元编号。 */
final readonly class SqlEvent
{
    public function __construct(
        public string $connectionName,
        public string $operation,
        public string $fingerprint,
        public float $durationMs,
        public SqlOutcome $outcome,
        public ?string $requestId,
        public ?string $taskId,
        public ?int $attempt,
    ) {
    }
}
