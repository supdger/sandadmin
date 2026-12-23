<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * L4 发布切换权威存储契约：维护当前激活制品版本与最高已提交 fence_token，
 * 通过预期旧版本比较（CAS）与单调 fence 校验杜绝重复激活与旧执行器回写。
 */
interface ReleaseSwitchStoreInterface
{
    public function currentReleaseId(): ?string;

    public function currentFenceToken(): int;

    /**
     * 原子条件切换：仅当当前版本等于 $expectedReleaseId 且 $fenceToken 严格有效时切换。
     * 必须在调用方提供的租约保护事务连接内执行；实现不得先验后放再切。
     *
     * @throws LockUnavailable release_conflict / stale_fence
     */
    public function compareAndSwitch(
        string $publisherId,
        string $candidateDir,
        ?string $expectedReleaseId,
        string $targetReleaseId,
        int $fenceToken,
        Connection $transaction,
    ): void;
}
