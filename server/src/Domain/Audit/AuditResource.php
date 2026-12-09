<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 被操作资源快照；id 为空会让审计无法定位对象，直接拒绝。 */
final readonly class AuditResource
{
    public function __construct(
        public string $type,
        public string $id,
        public string $label,
    ) {
        AuditText::requirePresent($this->type, '资源类型', 64);
        AuditText::requirePresent($this->id, '资源标识', 128);
        AuditText::requirePresent($this->label, '资源名称', 128);
    }
}
