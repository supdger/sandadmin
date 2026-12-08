<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 根据 next_run_time、当前时间与漏触发策略计算本轮要执行几次。 */
final class SchedulePlanner
{
    public static function plan(
        ScheduleSpec $spec,
        ?\DateTimeImmutable $expectedNext,
        \DateTimeImmutable $now,
        int $maxCatchup,
    ): SchedulePlan {
        if ($maxCatchup < 1) {
            throw new InvalidScheduleException('补跑上限必须为正整数');
        }
        if ($expectedNext === null) {
            return new SchedulePlan([], $spec->nextAfter($now));
        }
        $expectedNext = $expectedNext->setTimezone(new \DateTimeZone('UTC'));
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        if ($expectedNext > $now) {
            return new SchedulePlan([], $expectedNext);
        }

        if ($expectedNext < $now && $spec->misfire === MisfirePolicy::Skip) {
            return new SchedulePlan([], $spec->nextAfter($now));
        }
        if ($expectedNext < $now && $spec->misfire === MisfirePolicy::FireOnce) {
            return new SchedulePlan([$now], $spec->nextAfter($now));
        }

        // 准点与 run_all 共用逐次推进；run_all 超过上限时保留后续欠账，
        // 下个 tick 继续补，避免一次停机把事件循环卡死。
        $fireTimes = [];
        $occurrence = $expectedNext;
        while ($occurrence <= $now && count($fireTimes) < $maxCatchup) {
            $fireTimes[] = $occurrence;
            $following = $spec->nextAfter($occurrence);
            if ($following === null) {
                return new SchedulePlan($fireTimes, null);
            }
            $occurrence = $following;
        }

        return new SchedulePlan($fireTimes, $occurrence);
    }
}
