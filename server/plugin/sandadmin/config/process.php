<?php

declare(strict_types=1);

return [
    // 认领 sand_system_task_run 中可执行的任务并回写进度；
    // 轮询、租约、并发等参数统一在 plugin.sandadmin.task。
    'task_worker' => [
        'handler' => Sandadmin\Task\TaskWorker::class,
        'count' => max(1, (int) env('SANDADMIN_TASK_WORKERS', 1)),
        'constructor' => [],
    ],
    // 按宿主 log 配置各通道 retention 每日清理过期日志文件。
    'log_retention' => [
        'handler' => Sandadmin\Infra\Log\LogRetentionWorker::class,
        'count' => 1,
        'constructor' => [],
    ],
    // 缓存 TTL 清理与白名单预热维护。
    'cache_maintenance' => [
        'handler' => Sandadmin\Infra\Cache\CacheMaintenanceWorker::class,
        'count' => max(1, (int) env('SANDADMIN_CACHE_MAINTENANCE_WORKERS', 1)),
        'constructor' => [],
    ],
    // 独立认领并执行 sand_system_lifecycle_request 中的插件生命周期申请；
    // 网页只登记申请，由本进程在复核申请人资格后交由统一执行器执行。
    'lifecycle_worker' => [
        'handler' => Sandadmin\Module\Lifecycle\LifecycleWorker::class,
        'count' => 1,
        'constructor' => [],
    ],
];
