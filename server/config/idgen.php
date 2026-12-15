<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    // fixed 或 lease，必填且无默认；lease 模式禁止填写 node_id。
    'allocation_mode' => env('SAND_IDGEN_ALLOCATION_MODE', ''),
    // 汇聚这些 ID 的唯一发号域与本部署永久归属键。
    'domain_key' => env('SAND_IDGEN_DOMAIN_KEY', ''),
    'deployment_key' => env('SAND_IDGEN_DEPLOYMENT_KEY', ''),
    // 本部署分到的节点号段（闭区间，0-8191），格式 "起始-结束"。
    // 由部署按分段方案下发，不同部署的号段不得重叠；号段宽度至少容纳
    // 本机全部发号进程（web/task_worker/monitor/log_retention/插件进程；scheduler_worker 与 upload_session_cleanup 不发号不占槽位）。
    'node_range' => env('SAND_IDGEN_NODE_RANGE', ''),
    // fixed 模式的本机节点基值；lease 模式必须留空，包含字符串 0 也拒绝。
    'node_id' => env('SAND_IDGEN_NODE_ID', ''),
    // 时钟回拨拒发阈值（毫秒），契约上限 100，推荐显式配置 10。
    'max_clock_backwards_ms' => env('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS', ''),
    // 已完成 0008 的权威写主专用连接；不使用 DB_URL 或从库回退。
    'registry_url' => env('SAND_IDGEN_REGISTRY_URL', ''),
    // 独立窗口见证端 HTTPS 根地址及 mTLS 文件路径；禁止 URL 内凭据。
    'witness_url' => env('SAND_IDGEN_WITNESS_URL', ''),
    'witness_ca' => env('SAND_IDGEN_WITNESS_CA', ''),
    'witness_cert' => env('SAND_IDGEN_WITNESS_CERT', ''),
    'witness_key' => env('SAND_IDGEN_WITNESS_KEY', ''),
    // 生产启用准入证据：独立 witness、旧写主隔离、清白号段与签核引用绑定同一物理目标/部署号段。
    'production_evidence' => env('SAND_IDGEN_PRODUCTION_EVIDENCE', ''),
];
