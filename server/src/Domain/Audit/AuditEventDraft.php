<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 记录器接收的原始审计上下文。对象只随调用栈传递；敏感差异只允许活到
 * AuditEventFactory 脱敏完成前，脱敏后的事件才允许进入常驻内存缓冲。
 */
final readonly class AuditEventDraft
{
    /**
     * @param array<string, mixed> $changes 字段级差异；非空时每个字段必须是含 before/after 的数组
     * @param array<string, mixed> $metadata 排障补充字段，禁止放凭据明文
     */
    public function __construct(
        public AuditEventKind $kind,
        public string $action,
        public string $summary,
        public AuditActor $actor,
        public int $orgId,
        public string $traceId,
        public ?string $ip,
        public AuditResource $resource,
        public array $changes = [],
        public array $metadata = [],
        public bool $succeeded = true,
        public ?string $errorCode = null,
    ) {
        self::assertContext($this->action, $this->orgId, $this->traceId, $this->ip, $this->errorCode);
        if ($this->actor->type !== AuditActorType::System && $this->ip === null) {
            throw new \InvalidArgumentException('请求发起的审计事件必须带来源 IP');
        }
        AuditText::requirePresent($this->summary, '审计摘要', 255);
        if (in_array($this->kind, [AuditEventKind::PermissionChange, AuditEventKind::ConfigurationChange], true) && $this->changes === []) {
            throw new \InvalidArgumentException('权限变更与配置修改必须提供变更前后差异快照');
        }
        if ($this->kind === AuditEventKind::OrganizationSwitch) {
            $fromOrgId = $this->metadata['from_org_id'] ?? null;
            $toOrgId = $this->metadata['to_org_id'] ?? null;
            if (!is_int($fromOrgId) || !is_int($toOrgId) || $fromOrgId < 1 || $toOrgId < 1 || $fromOrgId === $toOrgId) {
                throw new \InvalidArgumentException('组织切换审计必须提供不同且为正整数的 from_org_id/to_org_id');
            }
        }
        self::assertDiffShape($this->changes);
    }

    /** @param array<string, mixed> $changes */
    private static function assertDiffShape(array $changes): void
    {
        foreach ($changes as $field => $diff) {
            if (trim($field) === '') {
                throw new \InvalidArgumentException('差异快照字段名不能为空');
            }
            if (!is_array($diff) || (!array_key_exists('before', $diff) && !array_key_exists('after', $diff))) {
                throw new \InvalidArgumentException('差异快照字段 ' . $field . ' 必须包含 before 或 after');
            }
        }
    }

    public static function assertContext(string $action, int $orgId, string $traceId, ?string $ip, ?string $errorCode): void
    {
        AuditText::requirePresent($action, '审计动作', 96);
        if (preg_match('/^[a-z][a-z0-9_]{0,95}$/', $action) !== 1) {
            throw new \InvalidArgumentException('审计动作必须是小写蛇形');
        }
        if ($orgId < 1) {
            throw new \InvalidArgumentException('组织 ID 必须是正整数');
        }
        AuditText::requirePresent($traceId, 'trace_id', 128);
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('来源 IP 非法');
        }
        if ($errorCode !== null) {
            AuditText::requirePresent($errorCode, '错误码', 64);
            if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $errorCode) !== 1) {
                throw new \InvalidArgumentException('错误码必须是大写蛇形');
            }
        }
    }
}
