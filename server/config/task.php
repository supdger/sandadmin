<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

return [
    // worker 轮询间隔（秒）
    'poll_interval' => 1.0,
    // 租约时长（秒）：执行期间靠心跳续租；过期未续租的 running 记录会被重新认领
    'lease_seconds' => 60,
    // 同一任务最多执行次数，超出后标记失败，不再重试
    'max_attempts' => 3,
    // 单次执行超时上限（秒），0 表示不限；timeouts 可按任务类型覆盖
    'timeout_seconds' => 300,
    'timeouts' => [],
    // 各类型同时运行的任务数上限，0 表示不限；concurrency 按类型覆盖
    'concurrency' => [],
    'default_concurrency' => 4,
    // 单次 tick 最多连续执行的任务数
    'max_batch' => 10,
    // 失败重试：指数退避 base*2^(attempt-1)，封顶 retry_max_seconds；
    // jitter_basis_points 是抖动幅度万分数（2000=±20%），测试可置 0 获得确定时间。
    'retry_base_seconds' => 5,
    'retry_max_seconds' => 300,
    'retry_jitter_basis_points' => 2000,
    // worker 收到停机/重载信号后等待在途任务的软上限；超时由租约回收兜底
    'drain_timeout_seconds' => 30,
];
