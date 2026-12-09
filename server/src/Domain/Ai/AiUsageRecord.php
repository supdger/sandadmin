<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 一次供应商尝试的计量事实；失败尝试也必须记录，成本为零。 */
final readonly class AiUsageRecord
{
    public function __construct(
        public int $orgId,
        public string $scene,
        public AiOperation $operation,
        public string $provider,
        public string $model,
        public AiUsage $usage,
        public int $latencyMs,
        public bool $succeeded,
        public ?string $failureKind,
        public string $requestId,
    ) {
        if ($orgId < 1 || $latencyMs < 0) {
            throw new \InvalidArgumentException('AI 计量记录的组织号或耗时非法');
        }
        if ($succeeded && $failureKind !== null) {
            throw new \InvalidArgumentException('成功记录不能携带失败类型');
        }
        if (!$succeeded && ($failureKind === null || !in_array($failureKind, AiProviderException::kinds(), true))) {
            throw new \InvalidArgumentException('失败记录必须携带合法失败类型');
        }
    }
}
