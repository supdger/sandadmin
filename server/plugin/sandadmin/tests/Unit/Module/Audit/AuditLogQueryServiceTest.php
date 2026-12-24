<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Audit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Audit\AuditModuleOptions;
use Sandadmin\Module\Audit\AuditLogQueryService;
use Sandadmin\Module\Audit\LogException;

final class AuditLogQueryServiceTest extends TestCase
{
    public function testMaskIpKeepsOnlyNetworkPrefix(): void
    {
        self::assertSame('192.168.*.*', AuditLogQueryService::maskIp('192.168.31.20'));
        self::assertSame('2001:db8::*', AuditLogQueryService::maskIp('2001:db8:85a3::8a2e:370:7334'));
        self::assertNull(AuditLogQueryService::maskIp(null));
        self::assertSame('***', AuditLogQueryService::maskIp('not-an-ip'));
    }

    public function testMaskIdentityMasksPhoneAndEmailButKeepsUsername(): void
    {
        self::assertSame('138****8000', AuditLogQueryService::maskIdentity('13800008000'));
        self::assertSame('v***@example.com', AuditLogQueryService::maskIdentity('viewer@example.com'));
        self::assertSame('admin', AuditLogQueryService::maskIdentity('admin'));
    }

    public function testOrdinaryLoginKeywordUsableOnlyWhenAccountIsFullyVisible(): void
    {
        self::assertFalse(AuditLogQueryService::ordinaryLoginKeywordUsable('13800008000'));
        self::assertFalse(AuditLogQueryService::ordinaryLoginKeywordUsable('+86 138 0000 8000'));
        self::assertFalse(AuditLogQueryService::ordinaryLoginKeywordUsable('viewer@example.com'));
        self::assertTrue(AuditLogQueryService::ordinaryLoginKeywordUsable('admin'));
    }

    public function testRejectsInvalidResultBeforeQuerying(): void
    {
        $service = $this->service();

        try {
            $service->loginLogs(['result' => 'unknown']);
            self::fail('非法结果筛选必须被拒绝');
        } catch (LogException $error) {
            self::assertArrayHasKey('result', $error->fields());
        }
    }

    public function testRejectsReversedTimeRangeBeforeQuerying(): void
    {
        $service = $this->service();

        try {
            $service->auditLogs(['start_time' => '2026-06-10', 'end_time' => '2026-06-09']);
            self::fail('开始时间晚于结束时间必须被拒绝');
        } catch (LogException $error) {
            self::assertArrayHasKey('end_time', $error->fields());
        }
    }

    public function testRejectsNonexistentCalendarDateBeforeQuerying(): void
    {
        $service = $this->service();

        foreach (['2026-02-30', '2026-99-99'] as $input) {
            try {
                $service->loginLogs(['start_time' => $input]);
                self::fail('不存在的日期必须被拒绝');
            } catch (LogException $error) {
                self::assertArrayHasKey('start_time', $error->fields());
            }
        }
    }

    public function testRejectsOversizedPageSizeBeforeQuerying(): void
    {
        $service = $this->service();

        try {
            $service->loginLogs(['page_size' => 101]);
            self::fail('超过上限的每页数量必须被拒绝');
        } catch (LogException $error) {
            self::assertArrayHasKey('page_size', $error->fields());
        }
    }

    private function service(): AuditLogQueryService
    {
        $connection = $this->createMock(Connection::class);

        return new AuditLogQueryService($connection, new AuditModuleOptions($connection));
    }
}
