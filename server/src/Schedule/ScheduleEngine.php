<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Psr\Log\LoggerInterface;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;
use Sandadmin\Task\Clock;
use Sandadmin\Task\TaskResidueException;

/**
 * 调度执行引擎：Redis 锁做第一道防重入，数据库行锁事务做最终一致兜底。
 * 进程中断时行锁事务回滚，next_run_time 保持原值，其他 worker 可按
 * misfire 策略接管；执行记录只在同一事务内随状态一起提交。
 */
final class ScheduleEngine
{
    public function __construct(
        private readonly ScheduleStore $store,
        private readonly ScheduleHandlerFactory $handlers,
        private readonly ScheduleLock $lock,
        private readonly Clock $clock,
        private readonly ScheduleConfig $config,
        private readonly string $ownerId,
        private readonly ?ResidentMemoryGuard $memoryGuard = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** 执行一轮到期调度，返回真实执行次数（skip 只推进时间，不计入）。 */
    public function tick(): int
    {
        $now = $this->clock->now();
        $entries = $this->store->dueEntries($now);
        $count = 0;
        foreach (array_slice($entries, 0, $this->config->maxBatch) as $entry) {
            $count += $this->runEntry($entry);
        }

        return $count;
    }

    private function runEntry(ScheduleEntry $candidate): int
    {
        $lease = null;
        $claim = null;
        try {
            $lease = $this->lock->acquire('schedule:' . $candidate->code, $this->config->lockTtlSeconds, $this->ownerId);
            if (!$lease instanceof ScheduleLease) {
                return 0;
            }
            $claim = $this->store->beginClaim($candidate->code, $this->clock->now());
            if (!$claim instanceof ScheduleClaimedRun) {
                return 0;
            }
            $entry = $claim->entry;
            $plan = SchedulePlanner::plan($entry->spec, $entry->nextRunTime, $this->clock->now(), $this->config->maxCatchup);
            if ($plan->fireTimes === []) {
                $this->store->completeClaim($claim, $plan->nextRunTime, null, $this->clock->now());
                $claim = null;

                return 0;
            }

            $executed = 0;
            $lastSucceeded = null;
            $nextRunTime = $plan->nextRunTime;
            foreach ($plan->fireTimes as $fireTime) {
                $runId = $this->store->startRun($claim, 'schedule', $this->clock->now());
                try {
                    $handler = $this->handlers->forCode($entry->code);
                    $handler->handle(new ScheduleContext($entry->code, $fireTime, $runId));
                    $residues = ($this->memoryGuard ?? new ResidentMemoryGuard())->sweep();
                    if ($residues !== []) {
                        throw new TaskResidueException($residues);
                    }
                    $this->store->finishRun($claim, $runId, true, $this->clock->now(), null, null);
                    $lastSucceeded = true;
                    $executed++;
                } catch (UnknownScheduleException) {
                    $this->store->finishRun($claim, $runId, false, $this->clock->now(), 'unknown_schedule', '调度处理器未登记');
                    $lastSucceeded = false;
                    break;
                } catch (\Throwable $exception) {
                    $this->report($exception, $entry->code);
                    $this->store->finishRun($claim, $runId, false, $this->clock->now(), 'handler_failed', '调度执行失败');
                    $lastSucceeded = false;
                    break;
                }

                $following = $entry->spec->nextAfter($fireTime);
                $nextRunTime = $following;
                if ($following === null) {
                    break;
                }
            }
            if ($lastSucceeded === false) {
                // 补跑中途失败：下次从失败这一次之后继续，不能悄悄吞掉剩余欠账。
                $failedFireTime = $plan->fireTimes[$executed] ?? null;
                if ($failedFireTime instanceof \DateTimeImmutable) {
                    $nextRunTime = $entry->spec->nextAfter($failedFireTime);
                }
            }
            $this->store->completeClaim($claim, $nextRunTime, $lastSucceeded, $this->clock->now());
            $claim = null;

            return $executed;
        } catch (\Throwable $exception) {
            if ($claim instanceof ScheduleClaimedRun) {
                $this->store->abortClaim($claim);
            }
            $this->report($exception, $candidate->code);

            return 0;
        } finally {
            $lease?->release();
        }
    }

    private function report(\Throwable $exception, string $code): void
    {
        $message = sprintf('schedule %s 执行异常 %s: %s', $code, $exception::class, $exception->getMessage());
        if ($this->logger !== null) {
            $this->logger->error($message, ['exception' => $exception::class]);

            return;
        }
        error_log($message);
    }
}
