<?php

declare(strict_types=1);

/**
 * 流式基础层进程组配置（J-5 / P0-13）：每进程挂路数上限初值 50–100 按压测定，
 * 心跳 15 秒、权限复查 30 秒、插件停用复查 5 秒、单流总时长硬顶 300 秒为设计定值。
 * max_requests / memory_limit_bytes 是进程回收阈值，0 表示不按该项回收。
 * max_requests 由 RuntimeGuardMiddleware 按请求计数触发 worker 平滑重启；
 * 内存水位统一走 runtime.memory_watermark_bytes（ProcessRecycle），
 * 不在这里重复配置。
 */
return [
    // 宿主登记的插件流式短期操作绑定表，形状为 operation => ['plugin' => 插件标识, 'handler' => 受信任回调]。
    // 只能由宿主装配显式写入；启动冻结时原样进入执行登记表，运行期禁止调用方替换。
    // 键 => ['plugin' => 插件标识, 'handler' => 回调, 'permission' => 权限码或 authenticated]；
    // 只有声明了 permission 的键开放 SSE 订阅入口。
    'plugin_stream_operations' => [],
    'profiles' => [
        // 普通 Web 请求进程组（MCP 请求也进这一组，U-3/M-03）。
        // 两项留环境变量口子：压测要单进程挂 100 路与 30 秒慢上游窗口，
        // 生产不写环境变量即取设计定值。
        'web' => [
            'stream_limit' => max(1, (int) env('SANDADMIN_STREAM_LIMIT', 80)),
            'idle_seconds' => max(1, (int) env('SANDADMIN_STREAM_IDLE_SECONDS', 30)),
            'stream_seconds' => 300,
            'heartbeat_seconds' => 15,
            'probe_seconds' => 30,
            'plugin_probe_seconds' => 5,
            'backpressure' => 'pause',
            // web 组按请求数平滑重启（3i P2 定值 10000）；内存侧靠水位软回收
            'max_requests' => 10000,
            'memory_limit_bytes' => 0,
        ],
        // AI 流式/长连接通道进程组（ai_stream_workers，300 路 ÷ 100 ≈ 3–4 进程）
        // 长连接不按请求数回收（max_requests=0），内存增长交给水位软回收
        'ai_stream' => [
            'stream_limit' => 100,
            'idle_seconds' => 30,
            'stream_seconds' => 300,
            'heartbeat_seconds' => 15,
            'probe_seconds' => 30,
            'plugin_probe_seconds' => 5,
            'backpressure' => 'pause',
            'max_requests' => 0,
            'memory_limit_bytes' => 0,
        ],
    ],
];
