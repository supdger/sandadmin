<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;

/**
 * 连接懒解析 sink：worker 启动和空缓冲周期刷盘都不碰数据库；
 * 只有真实事件批次到来才取本进程连接。工厂在每个批次边界重新求值，
 * 让独立连接先完成本轮探活/重建准备；绝不在审计事务中途替换物理连接。
 */
final class LazyAuditSink implements AuditEventSinkInterface
{
    /** @var \Closure(): Connection */
    private readonly \Closure $connectionFactory;

    private ?Connection $connection = null;

    private ?DbalAuditStore $store = null;

    /** @param \Closure(): Connection $connectionFactory 批次边界取连接；实现可在这里重置本轮连接探活状态 */
    public function __construct(\Closure $connectionFactory)
    {
        $this->connectionFactory = $connectionFactory;
    }

    public function appendBatch(array $events): void
    {
        if ($events === []) {
            return;
        }
        $connection = ($this->connectionFactory)();
        if (!$this->store instanceof DbalAuditStore || $this->connection !== $connection) {
            $this->connection = $connection;
            $this->store = new DbalAuditStore($connection);
        }
        $this->store->appendBatch($events);
    }
}
