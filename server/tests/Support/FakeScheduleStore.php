<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Support;

use Sandadmin\Schedule\InvalidScheduleException;
use Sandadmin\Schedule\ScheduleClaimedRun;
use Sandadmin\Schedule\ScheduleEntry;
use Sandadmin\Schedule\SchedulePlanner;
use Sandadmin\Schedule\ScheduleStore;

final class FakeScheduleStore implements ScheduleStore
{
    /** @var array<string, ScheduleEntry> */
    public array $entries = [];

    /** @var list<array{id:int,schedule_code:string,start_time:\DateTimeImmutable,fire_time:\DateTimeImmutable,finish_time:\DateTimeImmutable|null,succeeded:bool|null,error_code:string|null,claim_token:string,lease_expire_time:\DateTimeImmutable|null}> */
    public array $runs = [];

    private int $nextRunId = 1;

    public function dueEntries(\DateTimeImmutable $now, int $limit): array
    {
        $out = [];
        foreach ($this->entries as $entry) {
            if ($entry->enabled && ($entry->nextRunTime === null || $entry->nextRunTime <= $now)) {
                $out[] = $entry;
            }
        }
        usort($out, static fn (ScheduleEntry $a, ScheduleEntry $b): int => [$a->nextRunTime?->getTimestamp() ?? 0, $a->code] <=> [$b->nextRunTime?->getTimestamp() ?? 0, $b->code]);

        return array_slice($out, 0, max(0, $limit));
    }

    public function beginClaim(string $code, \DateTimeImmutable $now, int $leaseSeconds): ?ScheduleClaimedRun
    {
        $entry = $this->entries[$code] ?? null;
        if ($entry === null || !$entry->enabled || ($entry->nextRunTime !== null && $entry->nextRunTime > $now)) {
            return null;
        }

        foreach ($this->runs as $index => $run) {
            if ($run['schedule_code'] !== $code || $run['finish_time'] !== null) {
                continue;
            }
            if ($run['lease_expire_time'] !== null && $run['lease_expire_time'] > $now) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $leaseUntil = $this->leaseUntil($now, $leaseSeconds);
            $run['claim_token'] = $token;
            $run['start_time'] = $now;
            $run['lease_expire_time'] = $leaseUntil;
            $this->runs[$index] = $run;

            return new ScheduleClaimedRun($entry, $token, $run['id'], $run['fire_time']);
        }

        $plan = SchedulePlanner::plan($entry->spec, $entry->nextRunTime, $now, 1);
        if ($plan->fireTimes === []) {
            $this->replaceEntry($entry, $plan->nextRunTime);

            return null;
        }
        $fireTime = $plan->fireTimes[0];
        foreach ($this->runs as $run) {
            if ($run['schedule_code'] === $code && $run['fire_time'] == $fireTime && $run['finish_time'] !== null) {
                $this->replaceEntry($entry, $plan->nextRunTime);

                return null;
            }
        }

        $id = $this->nextRunId++;
        $token = bin2hex(random_bytes(16));
        $leaseUntil = $this->leaseUntil($now, $leaseSeconds);
        $this->runs[] = [
            'id' => $id,
            'schedule_code' => $code,
            'start_time' => $now,
            'fire_time' => $fireTime,
            'finish_time' => null,
            'succeeded' => null,
            'error_code' => null,
            'claim_token' => $token,
            'lease_expire_time' => $leaseUntil,
        ];
        $this->replaceEntry($entry, $plan->nextRunTime);

        return new ScheduleClaimedRun($entry, $token, $id, $fireTime);
    }

    public function renewClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now, int $leaseSeconds): bool
    {
        foreach ($this->runs as $index => $run) {
            if ($run['id'] !== $claim->runId || $run['schedule_code'] !== $claim->entry->code) {
                continue;
            }
            if ($run['claim_token'] !== $claim->claimToken || $run['finish_time'] !== null || $run['lease_expire_time'] === null || $run['lease_expire_time'] <= $now) {
                return false;
            }
            $run['lease_expire_time'] = $this->leaseUntil($now, $leaseSeconds);
            $this->runs[$index] = $run;

            return true;
        }

        return false;
    }

    public function finishRun(
        ScheduleClaimedRun $claim,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void {
        foreach ($this->runs as $index => $run) {
            if ($run['id'] !== $claim->runId || $run['schedule_code'] !== $claim->entry->code) {
                continue;
            }
            if ($run['claim_token'] !== $claim->claimToken || $run['finish_time'] !== null || $run['lease_expire_time'] === null || $run['lease_expire_time'] <= $finishTime) {
                throw new InvalidScheduleException('测试调度认领已失效');
            }
            $run['finish_time'] = $finishTime;
            $run['succeeded'] = $succeeded;
            $run['error_code'] = $errorCode;
            $run['lease_expire_time'] = null;
            $this->runs[$index] = $run;

            return;
        }
        throw new InvalidScheduleException('测试调度执行记录不存在');
    }

    public function abortClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now): void
    {
        try {
            $this->finishRun($claim, false, $now, 'interrupted', '调度执行中断');
        } catch (InvalidScheduleException) {
            // 已易主或已完结的实例不能覆盖。
        }
    }

    private function replaceEntry(ScheduleEntry $entry, ?\DateTimeImmutable $nextRunTime): void
    {
        $this->entries[$entry->code] = new ScheduleEntry(
            code: $entry->code,
            pluginCode: $entry->pluginCode,
            enabled: $entry->enabled,
            spec: $entry->spec,
            nextRunTime: $nextRunTime,
        );
    }

    private function leaseUntil(\DateTimeImmutable $now, int $leaseSeconds): \DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', $leaseSeconds));
    }
}
