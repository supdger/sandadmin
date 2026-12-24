<?php

declare(strict_types=1);

/**
 * 锁资源编译登记：同一资源的权威后端在此锁死，运行期没有按请求注册权限。
 * 同名改后端、动态入表、未登记资源一律拒绝；登记上限 128 条。
 * 数据库租约资源逐条显式登记；生命周期申请行锁只占位互斥，不承接执行租约。
 * 迁移锁、节点租约、任务认领与 schedule 各有独立机制，不在本登记内。
 */
return [
    'resources' => [
        // 缓存预热写入：数据库租约 + fencing token 写保护
        'host.cache.prewarm' => ['backend' => 'database'],
        // 缓存 TTL 清理：数据库租约 + fencing token 写保护
        'host.cache.cleanup' => ['backend' => 'database'],
        // 插件生命周期唯一执行器：数据库租约 + fencing token 写保护
        'host.plugin.lifecycle' => ['backend' => 'database'],
        // 网页生命周期申请登记单飞行锁：只占位行锁，不承接执行租约
        'host.package.enqueue' => ['backend' => 'database'],
        // 预热准备的同会话诊断：咨询锁，仅限同会话短操作
        'host.cache.prepare' => ['backend' => 'advisory'],
        // 缓存重建互斥：Redis 租约，只承受可容忍重复的重建，禁止承接严格写入
        'cache.rebuild:*' => ['backend' => 'redis'],
    ],
];
