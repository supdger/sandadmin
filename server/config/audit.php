<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Application\Audit\AuditConfig;

// 安全审计刷盘参数。 enabled 只控制 worker 内异步缓冲装配；审计写入故障始终
// fail-closed，不提供“丢事件继续跑”的降级开关。主进程加载配置时立即校验，
// 非法值必须在 fork worker 前拒启，不能让 worker 反复退出重启。
$audit = [
    'enabled' => env('SAND_AUDIT_ENABLED', 'true'),
    'batch_size' => env('SAND_AUDIT_BATCH_SIZE', 100),
    'max_buffered' => env('SAND_AUDIT_MAX_BUFFERED', 1000),
    'flush_seconds' => env('SAND_AUDIT_FLUSH_SECONDS', 1.0),
    'shutdown_sweep_seconds' => env('SAND_AUDIT_SHUTDOWN_SWEEP_SECONDS', 0.1),
];
AuditConfig::fromArray($audit, AuditConfig::isProductionEnvironment());

return $audit;
