<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

interface ScheduleStore
{
    /** @return list<ScheduleEntry> */
    public function dueEntries(\DateTimeImmutable $now, int $limit): array;

    /**
     * 短事务认领一个计划触发实例：锁定调度行、写入/接管执行记录、推进 next_run_time 后立刻提交。
     * 返回 null 表示无需执行（未到期、被其他 worker 持有、已执行或只初始化时间）。
     */
    public function beginClaim(string $code, \DateTimeImmutable $now, int $leaseSeconds): ?ScheduleClaimedRun;

    /**
     * 按认领令牌给未完成实例续租；令牌不匹配、已有终态或当前租约已过期时拒绝。
     */
    public function renewClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now, int $leaseSeconds): bool;

    /**
     * 条件完成执行结果：同一个短事务内回写执行记录与调度最近结果；
     * 认领令牌不匹配、租约过期或已有终态时整体拒绝。
     */
    public function finishRun(
        ScheduleClaimedRun $claim,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void;

    /** 执行链路基础设施异常时按令牌把本次实例标记为 interrupted；租约已易主则不覆盖。 */
    public function abortClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now): void;
}
