<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Tests\Support\AuditFixture;

final class AuditEventTest extends TestCase
{
    public function testDirectConstructionRejectsUnredactedSecret(): void
    {
        $draft = AuditFixture::draft(changes: ['note' => ['before' => 'token=abc123456', 'after' => 'x']]);

        $this->expectException(\InvalidArgumentException::class);
        new AuditEvent(
            '100000000000000001',
            $draft->kind,
            $draft->action,
            $draft->summary,
            $draft->actor,
            $draft->orgId,
            $draft->traceId,
            $draft->ip,
            $draft->resource,
            new \DateTimeImmutable('2026-12-07 12:00:00', new \DateTimeZone('UTC')),
            $draft->changes,
            [],
            true,
            null,
        );
    }

    public function testRejectsOversizedCanonicalPayload(): void
    {
        $draft = AuditFixture::draft(changes: ['large' => ['before' => null, 'after' => str_repeat('甲', 70000)]]);

        $this->expectException(\InvalidArgumentException::class);
        new AuditEvent(
            '100000000000000001',
            $draft->kind,
            $draft->action,
            $draft->summary,
            $draft->actor,
            $draft->orgId,
            $draft->traceId,
            $draft->ip,
            $draft->resource,
            new \DateTimeImmutable('2026-12-07 12:00:00', new \DateTimeZone('UTC')),
            $draft->changes,
            [],
            true,
            null,
        );
    }
}
