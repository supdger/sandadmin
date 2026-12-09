<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Application\Audit\AuditStartPreflight;

// 安全审计刷盘参数。 enabled 只控制专用 audit_relay 进程装配；审计写入故障始终
// fail-closed，不提供“丢事件继续跑”的降级开关。web 服务启动入口在 master fork
// worker 前校验本配置；stop/status、非服务命令与任务 CLI 跳过，避免失去运维手段。
$audit = [
    'enabled' => env('SAND_AUDIT_ENABLED', 'true'),
    'batch_size' => env('SAND_AUDIT_BATCH_SIZE', 100),
    'max_buffered' => env('SAND_AUDIT_MAX_BUFFERED', 1000),
    'max_buffered_bytes' => env('SAND_AUDIT_MAX_BUFFERED_BYTES', 4194304),
    'flush_seconds' => env('SAND_AUDIT_FLUSH_SECONDS', 1.0),
    'shutdown_sweep_seconds' => env('SAND_AUDIT_SHUTDOWN_SWEEP_SECONDS', 0.1),
    'shutdown_report_seconds' => env('SAND_AUDIT_SHUTDOWN_REPORT_SECONDS', 8.0),
];
AuditStartPreflight::assertCurrentEntry($audit);

return $audit;
