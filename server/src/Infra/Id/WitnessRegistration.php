<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 部署控制端登记请求；evidence 只是审计引用，不替代见证端自身的隔离验证。 */
final readonly class WitnessRegistration
{
    public function __construct(
        public string $domainKey,
        public int $expectedGeneration,
        public IdNodeTarget $target,
        public string $deploymentKey,
        public string $allocationMode,
        public int $rangeStart,
        public int $rangeEnd,
        public string $evidence,
        public string $authorizationToken = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'expected_generation' => (string) $this->expectedGeneration,
            'target' => $this->target->toArray(),
            'deployment_key' => $this->deploymentKey,
            'allocation_mode' => $this->allocationMode,
            'range_start' => (string) $this->rangeStart,
            'range_end' => (string) $this->rangeEnd,
            'evidence' => $this->evidence,
            'authorization_token' => $this->authorizationToken,
        ];
    }
}
