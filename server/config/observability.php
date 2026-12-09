<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // 慢查询阈值（毫秒）：只计数，不记录 SQL、参数、租户或用户。
    'slow_query_ms' => max(1, (int) env('SANDADMIN_SLOW_QUERY_MS', 200)),
    // Prometheus 抓取 Bearer 令牌；空值表示关闭抓取，避免同机代理误暴露。
    'metrics_token' => (string) env('SANDADMIN_METRICS_TOKEN', ''),
];
