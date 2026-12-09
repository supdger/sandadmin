<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Audit\AuditActor;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventDraft;
use Sandadmin\Domain\Audit\AuditEventKind;
use Sandadmin\Domain\Audit\AuditResource;

/** 审计测试夹具：统一合法上下文，单个测试只覆盖自己改坏的字段。 */
final class AuditFixture
{
    /**
     * @param null|array<string, mixed> $changes null 表示按事件类型给默认合法差异
     * @param array<string, mixed> $metadata
     * @param null|string $ip 来源地址；null 只适合 system actor 场景
     */
    public static function draft(AuditEventKind $kind = AuditEventKind::HighRiskOperation, ?array $changes = null, array $metadata = [], ?string $ip = '127.0.0.1'): AuditEventDraft
    {
        if ($kind === AuditEventKind::OrganizationSwitch && $metadata === []) {
            $metadata = ['from_org_id' => 1, 'to_org_id' => 2];
        }
        if ($changes === null) {
            $changes = in_array($kind, [
                AuditEventKind::PermissionChange,
                AuditEventKind::ConfigurationChange,
                AuditEventKind::HighRiskOperation,
            ], true) ? ['log_retention' => ['before' => 183, 'after' => 365]] : [];
        }

        return new AuditEventDraft(
            $kind,
            'update_setting',
            '更新了安全设置',
            AuditActor::user(7, '操作人甲'),
            1,
            'trace-fixture-1',
            $ip,
            new AuditResource('setting', 'security', '安全设置'),
            $changes,
            $metadata,
        );
    }

    /** @param array<string, mixed> $changes */
    public static function event(string $id = '100000000000000001', array $changes = [], int $orgId = 1): AuditEvent
    {
        $draft = self::draft(AuditEventKind::HighRiskOperation, $changes === [] ? null : $changes);

        return new AuditEvent(
            $id,
            $draft->kind,
            $draft->action,
            $draft->summary,
            $draft->actor,
            $orgId,
            $draft->traceId,
            $draft->ip,
            $draft->resource,
            new \DateTimeImmutable('2026-12-07 12:00:00.000000', new \DateTimeZone('UTC')),
            $draft->changes,
            [],
            true,
            null,
        );
    }
}
