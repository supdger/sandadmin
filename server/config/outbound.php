<?php

declare(strict_types=1);

/**
 * 统一出站 HTTP 客户端（src/Infra/Http）配置：三段超时、重试、响应体上限、
 * SSRF 协议/端口白名单与内部 CA 追加信任（env 前缀 SAND_OUTBOUND_*）。
 */
return [
    // TCP 建连超时（毫秒）
    'connect_timeout_ms' => (int) env('SAND_OUTBOUND_CONNECT_TIMEOUT_MS', 3000),
    // 读停滞超时（毫秒）：任意方向低于 1B/s 持续该时长即中止
    'read_timeout_ms' => (int) env('SAND_OUTBOUND_READ_TIMEOUT_MS', 10000),
    // 单次尝试整体超时（毫秒），含建连与传输
    'total_timeout_ms' => (int) env('SAND_OUTBOUND_TOTAL_TIMEOUT_MS', 15000),
    // 最大尝试次数（含首次）；幂等方法的传输错误与 retry_statuses 会重试
    'max_attempts' => (int) env('SAND_OUTBOUND_MAX_ATTEMPTS', 3),
    // 重试退避基数（毫秒）：第 n 次重试延迟 base*2^(n-1) 封顶 backoff_max，再加 [0,base] 抖动
    'backoff_base_ms' => (int) env('SAND_OUTBOUND_BACKOFF_BASE_MS', 200),
    'backoff_max_ms' => (int) env('SAND_OUTBOUND_BACKOFF_MAX_MS', 2000),
    // 响应体上限（字节），超出立即中止并在 OutboundResponse.truncated 标记
    'max_body_bytes' => (int) env('SAND_OUTBOUND_MAX_BODY_BYTES', 10 * 1024 * 1024),
    // 触发重试的 HTTP 状态码
    'retry_statuses' => [502, 503, 504],
    // 出站端口白名单：逗号分隔端口或闭区间，缺省仅 80/443
    'allowed_ports' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SAND_OUTBOUND_ALLOWED_PORTS', '80,443')),
    ), static fn (string $port): bool => $port !== '')),
    // 代理会绕开 DNS 钉住防护：必须保持空；设置 SAND_OUTBOUND_PROXY 将在启动期拒绝
    'proxy' => env('SAND_OUTBOUND_PROXY'),
    // 内部 CA 只追加信任：系统 bundle 路径 + 逗号分隔的内部 CA PEM 文件
    'system_ca_bundle_path' => env('SAND_OUTBOUND_SYSTEM_CA_BUNDLE_PATH'),
    'internal_ca_paths' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SAND_OUTBOUND_INTERNAL_CA_PATHS', '')),
    ), static fn (string $path): bool => $path !== '')),
    // SSRF 白名单：精确 host 或 *.后缀（大小写不敏感），逗号分隔；
    // 命中后该主机解析到的内网/保留地址才放行，公网主机不受影响
    'allow_private_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SAND_OUTBOUND_ALLOW_PRIVATE_HOSTS', '')),
    ), static fn (string $host): bool => $host !== '')),
    // 真实下游熔断：按 scheme 归一化后的 host:port 记账；Redis 跨 worker 共享。
    // 许可时限默认由客户端按 total*attempts+退避推导，也可显式覆盖。
    'circuit' => [
        'enabled' => filter_var(env('SAND_OUTBOUND_CIRCUIT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'driver' => env('SAND_OUTBOUND_CIRCUIT_DRIVER', 'redis'),
        'failure_percent' => (int) env('SAND_OUTBOUND_CIRCUIT_FAILURE_PERCENT', 50),
        'slow_percent' => (int) env('SAND_OUTBOUND_CIRCUIT_SLOW_PERCENT', 50),
        'slow_ms' => (int) env('SAND_OUTBOUND_CIRCUIT_SLOW_MS', 15000),
        'minimum_calls' => (int) env('SAND_OUTBOUND_CIRCUIT_MINIMUM_CALLS', 5),
        'window_size' => (int) env('SAND_OUTBOUND_CIRCUIT_WINDOW_SIZE', 20),
        'open_ms' => (int) env('SAND_OUTBOUND_CIRCUIT_OPEN_MS', 30000),
        'half_open_permits' => (int) env('SAND_OUTBOUND_CIRCUIT_HALF_OPEN_PERMITS', 1),
        'permit_ms' => (int) env('SAND_OUTBOUND_CIRCUIT_PERMIT_MS', 0),
    ],
];
