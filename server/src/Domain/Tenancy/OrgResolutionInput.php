<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 组织上下文解析输入。requestedOrgId 只表示用户明确选择的组织，
 * 不是可信授权结果；是否缺失、停用或越权由 provider 判死。
 */
final readonly class OrgResolutionInput
{
    public function __construct(
        public ?int $requestedOrgId,
        public ?string $userId,
        public string $traceId,
    ) {
        if ($this->requestedOrgId !== null && $this->requestedOrgId < 1) {
            throw new \InvalidArgumentException('组织号必须 ≥ 1');
        }
        if ($this->userId === '') {
            throw new \InvalidArgumentException('用户标识不能为空');
        }
        if ($this->traceId === '') {
            throw new \InvalidArgumentException('trace_id 不能为空');
        }
    }
}
