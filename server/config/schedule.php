<?php

declare(strict_types=1);

return [
    // scheduler_worker 轮询秒数；cron 精度是分钟，1 秒轮询只决定准点后的最大延迟
    'poll_interval' => 1.0,
    // 单轮最多处理多少条到期调度；补跑次数另有上限，防止停机恢复后打满事件循环
    'max_batch' => 20,
    // Redis 防重入锁 TTL；数据库行锁是最终兜底，TTL 到期不会导致重复执行
    'lock_ttl_seconds' => 300,
    // run_all 漏触发策略单轮最多补跑次数，剩余欠账下个 tick 继续
    'max_catchup' => 10,
    // worker 收到停机/重载信号后等待在途调度的软上限；超时由数据库租约回收兜底
    'drain_timeout_seconds' => 30,
];
