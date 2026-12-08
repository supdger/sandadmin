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
use Sandadmin\Schedule\ScheduleStore;

final class FakeScheduleStore implements ScheduleStore
{
    /** @var array<string, ScheduleEntry> */
    public array $entries = [];

    /** @var list<array{id:int,schedule_code:string,start_time:\DateTimeImmutable,finish_time:\DateTimeImmutable|null,succeeded:bool|null,error_code:string|null}> */
    public array $runs = [];

    /** @var array<string, bool> */
    private array $claimed = [];

    private int $nextRunId = 1;

    public function dueEntries(\DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($this->entries as $entry) {
            if ($entry->enabled && ($entry->nextRunTime === null || $entry->nextRunTime <= $now)) {
                $out[] = $entry;
            }
        }
        usort($out, static fn (ScheduleEntry $a, ScheduleEntry $b): int => [$a->nextRunTime?->getTimestamp() ?? 0, $a->code] <=> [$b->nextRunTime?->getTimestamp() ?? 0, $b->code]);

        return $out;
    }

    public function beginClaim(string $code, \DateTimeImmutable $now): ?ScheduleClaimedRun
    {
        $entry = $this->entries[$code] ?? null;
        if ($entry === null || isset($this->claimed[$code]) || !$entry->enabled || ($entry->nextRunTime !== null && $entry->nextRunTime > $now)) {
            return null;
        }
        $this->claimed[$code] = true;

        return new ScheduleClaimedRun($entry, $code . '-claim');
    }

    public function startRun(ScheduleClaimedRun $claim, string $trigger, \DateTimeImmutable $startTime): int
    {
        $this->assertActive($claim);
        $id = $this->nextRunId++;
        $this->runs[] = [
            'id' => $id,
            'schedule_code' => $claim->entry->code,
            'start_time' => $startTime,
            'finish_time' => null,
            'succeeded' => null,
            'error_code' => null,
        ];

        return $id;
    }

    public function finishRun(
        ScheduleClaimedRun $claim,
        int $runId,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void {
        $this->assertActive($claim);
        foreach ($this->runs as $index => $run) {
            if ($run['id'] === $runId && $run['schedule_code'] === $claim->entry->code) {
                $run['finish_time'] = $finishTime;
                $run['succeeded'] = $succeeded;
                $run['error_code'] = $errorCode;
                $this->runs[$index] = $run;

                return;
            }
        }
        throw new InvalidScheduleException('测试调度执行记录不存在');
    }

    public function completeClaim(
        ScheduleClaimedRun $claim,
        ?\DateTimeImmutable $nextRunTime,
        ?bool $lastSucceeded,
        \DateTimeImmutable $now,
    ): void {
        $this->assertActive($claim);
        $entry = $claim->entry;
        $this->entries[$entry->code] = new ScheduleEntry(
            code: $entry->code,
            pluginCode: $entry->pluginCode,
            enabled: $entry->enabled,
            spec: $entry->spec,
            nextRunTime: $nextRunTime,
        );
        unset($this->claimed[$entry->code]);
    }

    public function abortClaim(ScheduleClaimedRun $claim): void
    {
        unset($this->claimed[$claim->entry->code]);
    }

    private function assertActive(ScheduleClaimedRun $claim): void
    {
        if (!isset($this->claimed[$claim->entry->code])) {
            throw new InvalidScheduleException('测试调度认领已失效');
        }
    }
}
