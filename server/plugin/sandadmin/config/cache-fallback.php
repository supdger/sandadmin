<?php

declare(strict_types=1);

/**
 * DB 缓存兜底白名单（编译期静态声明，出厂为空）。
 * 只允许已经冻结的展示数据集：同一版本的内容变更必须发布新版本
 * （dataset_digest 变化）。鉴权、用户隐私、会话、幂等、用户可编辑
 * 实时字典一律拒登。启用兜底还需 CACHE_DB_FALLBACK=true 与部署槽位账。
 */
return [
    // 每 worker 同时一句查询、默认每秒 2 次、突发 2；部署包络上限
    // 32 次/秒、突发 32、并发 16（含滚动重叠），只能向下收紧。
    'budget' => [
        'rate_per_second' => max(1, min(32, (int) env('CACHE_FALLBACK_RATE_PER_SECOND', 2))),
        'burst' => max(1, min(32, (int) env('CACHE_FALLBACK_BURST', 2))),
        'max_concurrent' => max(1, min(16, (int) env('CACHE_FALLBACK_MAX_CONCURRENT', 1))),
    ],
    // 部署上限：最多 5000 个物理键、有效准备空间 64MiB 载荷（含两代共存）
    'max_entries' => 5000,
    'max_bytes' => 64 * 1024 * 1024,
    // 预热 DB TTL 默认 1800s，允许 60-7200s
    'prewarm_ttl_seconds' => max(60, min(7200, (int) env('CACHE_PREWARM_TTL_SECONDS', 1800))),
    // 静态白名单：domain/schema_version/release_version/dataset_digest/max_entries/max_bytes。
    // 出厂为空——未登记任何数据集时兜底路径全部按不可用结束。
    'allowlist' => [],
];
