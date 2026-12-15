<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 任务入队信封：业务类型、业务载荷、幂等键与可选首次可执行时间。
 * 信封只是入队输入；执行状态仍以 TaskRun 为准。
 */
final readonly class TaskEnvelope
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $type,
        public array $payload,
        public int $createdBy,
        public ?string $idempotencyKey = null,
        public ?\DateTimeImmutable $availableTime = null,
        public ?string $requestId = null,
        public ?string $traceId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function delayed(
        string $type,
        array $payload,
        int $createdBy,
        \DateTimeImmutable $availableTime,
        ?string $idempotencyKey = null,
    ): self {
        return new self($type, $payload, $createdBy, $idempotencyKey, $availableTime);
    }
}
