<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 统一审计记录器：认证、权限、组织切换、高危操作、配置修改、敏感导出共用同一入口。 */
final readonly class AuditRecorder
{
    public function __construct(
        private AuditEventFactory $factory,
        private AuditEventQueueInterface $buffer,
        private AuditEventSinkInterface $durableSink,
    ) {
    }

    /**
     * 安全类业务写默认入口：经审计专用独立连接同步持久提交；返回时审计已经
     * 落盘确认，业务随后提交或回滚都不会把审计证据一起撤掉。
     */
    public function record(AuditEventDraft $draft): AuditEvent
    {
        $event = $this->factory->create($draft);
        $this->durableSink->appendBatch([$event]);

        return $event;
    }

    /** 显式异步入口：只允许不绑定业务写原子性、或上游已持久化的审计流量使用。 */
    public function recordAsync(AuditEventDraft $draft): AuditEvent
    {
        $event = $this->factory->create($draft);
        $this->buffer->append($event);

        return $event;
    }
}
