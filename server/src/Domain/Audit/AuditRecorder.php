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
        private AuditEventBuffer $buffer,
        private AuditEventSinkInterface $durableSink,
    ) {
    }

    /**
     * 安全类业务写默认入口：同步追加到调用方当前数据库事务；返回时审计已随
     * 同一事务待提交，业务回滚时审计一起回滚，不允许“业务没了审计还在”。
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
