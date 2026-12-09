<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditActor;
use Sandadmin\Domain\Audit\AuditEventDraft;
use Sandadmin\Domain\Audit\AuditEventKind;
use Sandadmin\Domain\Audit\AuditResource;

final class AuditEventDraftTest extends TestCase
{
    public function testRejectsMissingOrganizationContext(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(orgId: 0);
    }

    public function testRejectsEmptyTraceId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(traceId: '');
    }

    public function testRejectsInvalidSourceIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(ip: '999.999.1.1');
    }

    public function testRejectsTraceIdWithControlCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(traceId: "trace-1\nforged");
    }

    public function testPermissionChangeRequiresDiffSnapshot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(kind: AuditEventKind::PermissionChange, changes: []);
    }

    public function testDiffSnapshotMustContainBeforeOrAfter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(changes: ['name' => 'x']);
    }

    public function testRejectsMalformedErrorCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(errorCode: 'lower_code');
    }

    public function testRequestInitiatedEventRequiresSourceIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(ip: null);
    }

    public function testOrganizationSwitchRequiresDistinctOrganizationEvidence(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->draft(kind: AuditEventKind::OrganizationSwitch, metadata: ['from_org_id' => 1, 'to_org_id' => 1]);
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $metadata
     */
    private function draft(
        AuditEventKind $kind = AuditEventKind::HighRiskOperation,
        int $orgId = 1,
        string $traceId = 'trace-context-1',
        ?string $ip = '127.0.0.1',
        array $changes = ['enabled' => ['before' => false, 'after' => true]],
        array $metadata = [],
        ?string $errorCode = null,
    ): AuditEventDraft {
        return new AuditEventDraft(
            $kind,
            'update_setting',
            '更新了安全设置',
            AuditActor::user(7, '操作人甲'),
            $orgId,
            $traceId,
            $ip,
            new AuditResource('setting', 'security', '安全设置'),
            $changes,
            $metadata,
            true,
            $errorCode,
        );
    }
}
