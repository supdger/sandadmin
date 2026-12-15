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
 * 调度执行引擎：Redis 锁做第一道防重入，数据库短事务认领加条件完成做最终兜底。
 * 业务 handler 永远在数据库事务外执行；计划触发实例由唯一索引绑定，崩溃接管
 * 复用同一实例身份，旧持有人的晚到回写被令牌与租约条件拒绝。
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
        $count = 0;
        foreach ($this->store->dueEntries($now, $this->config->maxBatch) as $entry) {
            $count += $this->runEntry($entry);
        }

        return $count;
    }

    private function runEntry(ScheduleEntry $candidate): int
    {
        $lease = null;
        $activeClaim = null;
        try {
            $lease = $this->lock->acquire('schedule:' . $candidate->code, $this->config->lockTtlSeconds, $this->ownerId);
            if (!$lease instanceof ScheduleLease) {
                return 0;
            }

            $executed = 0;
            for ($catchup = 0; $catchup < $this->config->maxCatchup; $catchup++) {
                $claim = $this->store->beginClaim($candidate->code, $this->clock->now(), $this->config->lockTtlSeconds);
                if (!$claim instanceof ScheduleClaimedRun) {
                    break;
                }
                $activeClaim = $claim;
                if (!$this->executeClaim($claim, $lease)) {
                    break;
                }
                $activeClaim = null;
                $executed++;
            }

            return $executed;
        } catch (\Throwable $exception) {
            if ($activeClaim instanceof ScheduleClaimedRun) {
                $this->store->abortClaim($activeClaim, $this->clock->now());
            }
            $this->report($exception, $candidate->code);

            return 0;
        } finally {
            $lease?->release();
        }
    }

    /** 执行一个已认领实例；上下文清理与残留检查固定放在 finally，异常也不能漏。 */
    private function executeClaim(ScheduleClaimedRun $claim, ScheduleLease $lease): bool
    {
        $errorCode = null;
        $errorMessage = null;
        try {
            $heartbeat = new ScheduleHeartbeat($this->store, $claim, $lease, $this->clock, $this->config->lockTtlSeconds);
            $handler = $this->handlers->forCode($claim->entry->code);
            $handler->handle(new ScheduleContext($claim->entry->code, $claim->fireTime, $claim->runId, $heartbeat));
            $heartbeat->renew();
        } catch (UnknownScheduleException) {
            $errorCode = 'unknown_schedule';
            $errorMessage = '调度处理器未登记';
        } catch (\Throwable $exception) {
            $this->report($exception, $claim->entry->code);
            $errorCode = 'handler_failed';
            $errorMessage = '调度执行失败';
        } finally {
            $residues = [];
            try {
                $residues = ($this->memoryGuard ?? new ResidentMemoryGuard())->sweep();
            } catch (\Throwable $exception) {
                $residues = ['上下文清理失败: ' . $exception::class];
            }
            if ($residues !== [] && $errorCode === null) {
                $errorCode = 'resident_residue';
                $errorMessage = (new TaskResidueException($residues))->getMessage();
            }
        }
        $succeeded = $errorCode === null;
        try {
            $this->store->finishRun($claim, $succeeded, $this->clock->now(), $errorCode, $errorMessage);

            return $succeeded;
        } catch (\Throwable $exception) {
            // 令牌过期或已易主时不能覆盖新持有人；实例留待数据库租约兜底接管。
            $this->report($exception, $claim->entry->code);

            return false;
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
