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
        if ($expectedNext === null && !$spec->isOnce()) {
            // 循环调度没有“第一次”，初始化只建立基线、不补跑安装前的触发。
            return new SchedulePlan([], $spec->nextAfter($now));
        }
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        if ($expectedNext === null) {
            // 单次任务有且仅有一次触发：初始化不能因为轮询恰好落在触发秒
            // 之后零点几秒就把它当过期跳过——到期即按准点/漏触发逻辑执行。
            $expectedNext = $spec->onceTime();
            if ($expectedNext === null) {
                throw new InvalidScheduleException('单次调度缺少触发时间');
            }
        }
        $expectedNext = $expectedNext->setTimezone(new \DateTimeZone('UTC'));
        if ($expectedNext > $now) {
            return new SchedulePlan([], $expectedNext);
        }

        // cron 触发点落在整分，而 SystemClock 带毫秒/微秒：准点轮询几乎总是
        // 比触发点晚零点几秒。漏触发只按整分判定——落入当前分钟的触发算准点，
        // 否则 skip 策略会把每一次准点执行都误当漏触发丢弃。
        $nowMinute = $now->setTime((int) $now->format('H'), (int) $now->format('i'), 0);
        $missed = $expectedNext < $nowMinute;

        if ($missed && $spec->misfire === MisfirePolicy::Skip) {
            return new SchedulePlan([], $spec->nextAfter($now));
        }
        if ($missed && $spec->misfire === MisfirePolicy::FireOnce) {
            // 合并补跑仍绑定第一个错过的计划触发点；否则崩溃接管会用新的 now
            // 生成另一份实例身份，绕过同一计划触发实例的幂等约束。
            return new SchedulePlan([$expectedNext], $spec->nextAfter($now));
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
