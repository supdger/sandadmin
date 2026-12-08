<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;

/**
 * 连接懒解析 sink：worker 启动和空缓冲周期刷盘都不碰数据库；
 * 只有第一批真实事件落盘时才解析本进程连接，未安装/未配置宿主因此不会因空审计队列拒启。
 */
final class LazyAuditSink implements AuditEventSinkInterface
{
    /** @var \Closure(): Connection */
    private readonly \Closure $connectionFactory;

    private ?DbalAuditStore $store = null;

    /** @param \Closure(): Connection $connectionFactory */
    public function __construct(\Closure $connectionFactory)
    {
        $this->connectionFactory = $connectionFactory;
    }

    public function appendBatch(array $events): void
    {
        if ($events === []) {
            return;
        }
        $this->store()->appendBatch($events);
    }

    private function store(): DbalAuditStore
    {
        if (!$this->store instanceof DbalAuditStore) {
            $connection = ($this->connectionFactory)();
            $this->store = new DbalAuditStore($connection);
        }

        return $this->store;
    }
}
