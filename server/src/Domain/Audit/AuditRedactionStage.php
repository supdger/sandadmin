<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计脱敏管道的一段；每段必须是纯函数，不读请求态、配置或存储。 */
interface AuditRedactionStage
{
    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public function redactArray(array $payload): array;

    public function redactText(string $text): string;
}
