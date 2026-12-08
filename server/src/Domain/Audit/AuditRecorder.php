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
    ) {
    }

    /** 先脱敏建成不可变事件，再入常驻内存缓冲；缓冲满或刷盘失败会抛错拒绝。 */
    public function record(AuditEventDraft $draft): AuditEvent
    {
        $event = $this->factory->create($draft);
        $this->buffer->append($event);

        return $event;
    }
}
