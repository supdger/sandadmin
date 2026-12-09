<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计操作人快照。id 统一字符串形状，避免 64 位编号在跨语言输出中丢精度。 */
final readonly class AuditActor
{
    public function __construct(
        public AuditActorType $type,
        public ?string $id,
        public string $name,
    ) {
        AuditText::requirePresent($this->name, '操作人名称', 64);
        if ($this->id !== null) {
            AuditText::requirePresent($this->id, '操作人号', 64);
        }
        if (in_array($this->type, [AuditActorType::User, AuditActorType::Machine], true) && $this->id === null) {
            throw new \InvalidArgumentException('用户或机器身份的审计事件必须带操作人号');
        }
        if (in_array($this->type, [AuditActorType::System, AuditActorType::Anonymous], true) && $this->id !== null) {
            throw new \InvalidArgumentException('系统或匿名身份不允许伪造操作人号');
        }
    }

    public static function user(int|string $id, string $name): self
    {
        return new self(AuditActorType::User, (string) $id, $name);
    }

    public static function machine(int|string $id, string $name): self
    {
        return new self(AuditActorType::Machine, (string) $id, $name);
    }

    public static function system(): self
    {
        return new self(AuditActorType::System, null, 'system');
    }

    public static function anonymous(string $name = 'anonymous'): self
    {
        return new self(AuditActorType::Anonymous, null, $name);
    }
}
