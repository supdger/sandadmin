<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 组织配额原子账本端口。reserve 必须在共享存储中原子校验并扣预留；
 * 生产实现禁止用进程内存计数。settle 把预留调整为实际用量，release 在失败后释放预留。
 */
interface AiQuotaStore
{
    /**
     * tokenLimit/costLimit 为 0 表示该维度不限量；限额判断与扣预留必须在同一原子操作内。
     *
     * @throws AiException 配额不足或账本不可用
     */
    public function reserve(int $orgId, string $period, int $tokens, int $costMicros, int $tokenLimit, int $costLimit, int $leaseSeconds = 180): AiQuotaLease;

    /** 结算量不得超过 lease 预留量；超出是实现错误，必须 fail-closed。 */
    public function settle(AiQuotaLease $lease, int $consumedTokens, int $consumedCostMicros): void;

    public function release(AiQuotaLease $lease): void;
}
