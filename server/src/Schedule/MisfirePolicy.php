<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 漏触发策略：跳过、补一次、或按上限逐次补跑。 */
enum MisfirePolicy: string
{
    case Skip = 'skip';
    case FireOnce = 'fire_once';
    case RunAll = 'run_all';

    public static function parse(mixed $value): self
    {
        if (!is_string($value)) {
            throw new InvalidScheduleException('漏触发策略必须是字符串');
        }
        $policy = self::tryFrom($value);
        if ($policy === null) {
            throw new InvalidScheduleException('漏触发策略取值不正确');
        }

        return $policy;
    }
}
