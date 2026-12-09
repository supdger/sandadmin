<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 审计字段准入策略。事件基础设施不能预知调用方会塞进什么形状，因此
 * 按事件类型封闭 changes/metadata 入口；新增字段必须有明确审计语义后
 * 显式登记，不能让任意嵌套数据借审计通道绕过脱敏审查。
 */
final class AuditEventPolicy
{
    /** @var array<string, list<string>> */
    private const METADATA_KEYS = [
        'authentication' => ['method', 'failure_reason', 'mfa_result', 'sudo_result'],
        'permission_change' => ['target_type', 'target_id'],
        'organization_switch' => ['from_org_id', 'to_org_id'],
        'high_risk_operation' => ['operation', 'affected_count', 'approval_id', 'idempotency_key'],
        'configuration_change' => ['scope'],
        'sensitive_export' => ['format', 'row_count', 'filter_hash', 'export_id'],
    ];

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $metadata
     */
    public static function assertAllowed(AuditEventKind $kind, array $changes, array $metadata): void
    {
        self::assertChanges($kind, $changes);
        self::assertMetadata($kind, $metadata);
    }

    /** @param array<string, mixed> $changes */
    private static function assertChanges(AuditEventKind $kind, array $changes): void
    {
        $diffAllowed = in_array($kind, [
            AuditEventKind::PermissionChange,
            AuditEventKind::ConfigurationChange,
            AuditEventKind::HighRiskOperation,
        ], true);
        if (!$diffAllowed && $changes !== []) {
            throw new \InvalidArgumentException('该审计事件类型不允许携带 before/after 差异快照');
        }
        foreach ($changes as $field => $diff) {
            self::assertFieldName($field, '差异快照字段');
            if (!is_array($diff)) {
                throw new \InvalidArgumentException('差异快照字段 ' . $field . ' 必须是 before/after 数组');
            }
            foreach ($diff as $key => $_value) {
                if ($key !== 'before' && $key !== 'after') {
                    throw new \InvalidArgumentException('差异快照字段 ' . $field . ' 只允许 before/after 两个键');
                }
            }
            if (!array_key_exists('before', $diff) && !array_key_exists('after', $diff)) {
                throw new \InvalidArgumentException('差异快照字段 ' . $field . ' 必须包含 before 或 after');
            }
        }
    }

    /** @param array<string, mixed> $metadata */
    private static function assertMetadata(AuditEventKind $kind, array $metadata): void
    {
        $allowed = self::METADATA_KEYS[$kind->value];
        foreach ($metadata as $field => $value) {
            self::assertFieldName($field, '审计排障字段');
            if (!in_array($field, $allowed, true)) {
                throw new \InvalidArgumentException('审计排障字段 ' . $field . ' 不在该事件类型准入清单内');
            }
            if ($value !== null && !is_scalar($value)) {
                throw new \InvalidArgumentException('审计排障字段 ' . $field . ' 只允许标量或 null');
            }
        }
    }

    private static function assertFieldName(mixed $field, string $label): void
    {
        if (!is_string($field) || preg_match('/^[a-z][a-z0-9_]{0,63}(\.[a-z][a-z0-9_]{0,63})*$/', $field) !== 1) {
            throw new \InvalidArgumentException($label . ' 必须是小写蛇形或点分小写蛇形');
        }
    }
}
