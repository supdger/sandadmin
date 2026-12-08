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
    public function dueEntries(\DateTimeImmutable $now): array;

    /** 行锁认领；已有其他 worker 持锁时返回 null。事务直到 complete/abort 才结束。 */
    public function beginClaim(string $code, \DateTimeImmutable $now): ?ScheduleClaimedRun;

    /** 在认领事务内插入一条执行记录并返回 id。 */
    public function startRun(ScheduleClaimedRun $claim, string $trigger, \DateTimeImmutable $startTime): int;

    /** 在认领事务内回写执行结果。 */
    public function finishRun(
        ScheduleClaimedRun $claim,
        int $runId,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void;

    /** 更新调度时间/结果并提交行锁事务。lastSucceeded 为 null 表示本轮没有真实执行。 */
    public function completeClaim(
        ScheduleClaimedRun $claim,
        ?\DateTimeImmutable $nextRunTime,
        ?bool $lastSucceeded,
        \DateTimeImmutable $now,
    ): void;

    /** 执行链路异常时回滚行锁事务，保持 next_run_time 不丢触发。 */
    public function abortClaim(ScheduleClaimedRun $claim): void;
}
