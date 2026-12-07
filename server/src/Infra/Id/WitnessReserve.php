<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** witness reserve 请求：operation_id 绑定完整载荷，禁止换载荷复用。 */
final readonly class WitnessReserve
{
    public function __construct(
        public int $generation,
        public IdNodeTarget $target,
        public int $nodeId,
        public ?int $expectedUntilMs,
        public int $newUntilMs,
        public string $operationId,
    ) {
        if (strlen($operationId) !== 32 || preg_match('/^[0-9a-f]{32}$/', $operationId) !== 1) {
            throw new \InvalidArgumentException('见证操作 ID 必须是 16 字节小写十六进制');
        }
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'generation' => (string) $this->generation,
            'target' => $this->target->toArray(),
            'node_id' => (string) $this->nodeId,
            'expected_until_ms' => $this->expectedUntilMs === null ? null : (string) $this->expectedUntilMs,
            'new_until_ms' => (string) $this->newUntilMs,
            'operation_id' => $this->operationId,
        ];
    }
}
