<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Audit;

use Doctrine\DBAL\Types\Types;
use Sandadmin\Domain\Audit\AuditModuleOption;
use Sandadmin\Infra\Audit\AuditModuleOptions;
use Sandadmin\Module\Audit\AuditLogQueryService;
use Sandadmin\Module\Audit\LogException;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;

/** 日志只读查询的真实数据库行为：筛选、分页、时间范围与输出脱敏。 */
final class AuditLogQueryTest extends OrgCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->conn)) {
            return;
        }
        $this->conn->executeStatement('DELETE FROM sand_system_audit_log');
        $this->conn->executeStatement('DELETE FROM sand_system_login_log');
    }

    public function testLoginLogsFilterPaginateAndMaskSensitiveFields(): void
    {
        $this->insertLoginLog(null, '13800008000', false, 'bad_password', '192.168.31.20', '2026-06-09 13:12:00');
        $this->insertLoginLog(null, 'viewer@example.com', false, 'captcha_failed', '192.168.31.21', '2026-06-01 00:00:00');
        $this->insertLoginLog(null, 'admin', true, null, '2001:db8:85a3::8a2e:370:7334', '2026-06-10 02:30:00');

        $service = $this->service();
        $failedPhone = $service->loginLogs(['keyword' => '13800008000', 'result' => 'failed'], true);
        self::assertSame(1, $failedPhone['total']);
        $item = $failedPhone['items'][0];
        self::assertSame('138****8000', $item['username_input']);
        self::assertSame('192.168.*.*', $item['ip']);
        self::assertFalse($item['succeeded']);

        $firstPage = $service->loginLogs(['page' => 1, 'page_size' => 1]);
        self::assertSame(3, $firstPage['total']);
        self::assertCount(1, $firstPage['items']);
        $secondPage = $service->loginLogs(['page' => 2, 'page_size' => 1]);
        self::assertCount(1, $secondPage['items']);
        self::assertNotSame($firstPage['items'][0]['id'], $secondPage['items'][0]['id']);

        $oneDay = $service->loginLogs(['start_time' => '2026-06-09', 'end_time' => '2026-06-09']);
        self::assertSame(1, $oneDay['total']);
        self::assertSame('138****8000', $oneDay['items'][0]['username_input']);

        $all = $service->loginLogs([]);
        $ipv6 = $all['items'][0];
        self::assertSame('admin', $ipv6['username_input']);
        self::assertSame('2001:db8::*', $ipv6['ip']);
    }

    public function testLoginAccountSearchIsExactAndFormattedPhonesStayMasked(): void
    {
        $this->insertLoginLog(null, '+86 138 0000 8000', false, 'bad_password', '192.168.31.22', '2026-06-09 13:12:00');

        $service = $this->service();
        $partial = $service->loginLogs(['keyword' => '138 0000'], true);
        self::assertSame(0, $partial['total']);

        $exact = $service->loginLogs(['keyword' => '+86 138 0000 8000'], true);
        self::assertSame(1, $exact['total']);
        self::assertSame('861****8000', $exact['items'][0]['username_input']);
        $loginTime = $exact['items'][0]['login_time'] ?? null;
        self::assertIsString($loginTime);
        self::assertStringEndsWith('+00:00', $loginTime);
    }

    public function testOrdinaryLoginLogReaderCannotProbeMaskedAccountsByKeywordOrCount(): void
    {
        $this->insertLoginLog(null, '13800008000', false, 'bad_password', '192.168.31.20', '2026-06-09 13:12:00');
        $this->insertLoginLog(null, 'viewer@example.com', false, 'captcha_failed', '192.168.31.21', '2026-06-09 13:13:00');
        $this->insertLoginLog(null, 'admin', true, null, '192.168.31.22', '2026-06-09 13:14:00');

        $service = $this->service();
        $phoneGuess = $service->loginLogs(['keyword' => '13800008000']);
        $phoneMiss = $service->loginLogs(['keyword' => '13800009999']);
        $emailGuess = $service->loginLogs(['keyword' => 'viewer@example.com']);
        $emailMiss = $service->loginLogs(['keyword' => 'nobody@example.com']);

        self::assertSame($phoneMiss['total'], $phoneGuess['total']);
        self::assertSame($phoneMiss['items'], $phoneGuess['items']);
        self::assertSame($emailMiss['total'], $emailGuess['total']);
        self::assertSame($emailMiss['items'], $emailGuess['items']);
        self::assertSame(3, $phoneGuess['total']);

        $visibleAccount = $service->loginLogs(['keyword' => 'admin']);
        self::assertSame(1, $visibleAccount['total']);
        self::assertSame('admin', $visibleAccount['items'][0]['username_input']);
    }

    public function testBrowserLocalDayIsoFiltersUseAbsoluteInstants(): void
    {
        $this->insertLoginLog(null, 'before-midnight', true, null, '192.168.31.30', '2026-06-09 15:30:00');
        $this->insertLoginLog(null, 'after-midnight', true, null, '192.168.31.31', '2026-06-09 16:30:00');

        $rows = $this->service()->loginLogs([
            'start_time' => '2026-06-09T00:00:00+08:00',
            'end_time' => '2026-06-09T23:59:59.999+08:00',
        ]);

        self::assertSame(1, $rows['total']);
        self::assertSame('before-midnight', $rows['items'][0]['username_input']);
    }

    public function testAuditLogsFilterAndRedactLegacySensitiveChanges(): void
    {
        $this->insertAuditLog('user', '编辑了用户张三', 'user', 'u-1', '张三', true, [
            'phone' => ['before' => '13800008000', 'after' => '13800008001'],
            'password' => ['before' => 'old-secret', 'after' => 'new-secret'],
            'nickname' => ['before' => '张三', 'after' => '张三丰'],
        ], '203.0.113.10', '2026-06-09 08:20:00');
        $this->insertAuditLog('role', '保存了角色运营专员的权限', 'role', 'r-1', '运营专员', true, [
            'permission_codes' => ['before' => [], 'after' => ['system:user:index']],
        ], '203.0.113.11', '2026-06-10 02:40:00');
        $this->insertAuditLog('menu', '调整了菜单排序', 'menu', 'system', '系统', false, null, null, '2026-06-01 01:00:00');

        $service = $this->service();
        $userRows = $service->auditLogs(['module' => 'user']);
        self::assertSame(1, $userRows['total']);
        $item = $userRows['items'][0];
        self::assertSame('203.0.*.*', $item['ip']);
        self::assertIsArray($item['changes']);
        $changes = $item['changes'];
        $phone = $changes['phone'] ?? null;
        $password = $changes['password'] ?? null;
        $nickname = $changes['nickname'] ?? null;
        self::assertIsArray($phone);
        self::assertIsArray($password);
        self::assertIsArray($nickname);
        self::assertSame('[已脱敏]', $phone['before']);
        self::assertSame('[已脱敏]', $password['after']);
        self::assertSame('[已脱敏]', $nickname['before']);
        $encoded = json_encode($changes, JSON_UNESCAPED_UNICODE);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('13800008000', $encoded);
        self::assertStringNotContainsString('new-secret', $encoded);

        $failed = $service->auditLogs(['result' => 'failed']);
        self::assertSame(1, $failed['total']);
        self::assertSame('menu', $failed['items'][0]['module']);

        $keyword = $service->auditLogs(['keyword' => '运营专员']);
        self::assertSame(1, $keyword['total']);
        self::assertSame('role', $keyword['items'][0]['module']);

        $range = $service->auditLogs(['start_time' => '2026-06-09', 'end_time' => '2026-06-09']);
        self::assertSame(1, $range['total']);
        self::assertSame('user', $range['items'][0]['module']);

        $options = $service->moduleOptions();
        $keys = array_map(static fn (AuditModuleOption $option): string => $option->key, $options['items']);
        self::assertContains('user', $keys);
        self::assertContains('audit_log', $keys);
    }

    public function testInvalidModuleFilterIsRejected(): void
    {
        try {
            $this->service()->auditLogs(['module' => 'user;drop']);
            self::fail('非法模块筛选必须被拒绝');
        } catch (LogException $error) {
            self::assertArrayHasKey('module', $error->fields());
        }
    }

    private function service(): AuditLogQueryService
    {
        return new AuditLogQueryService($this->conn, new AuditModuleOptions($this->conn));
    }

    private function insertLoginLog(?int $userId, string $username, bool $succeeded, ?string $reason, string $ip, string $loginTime): void
    {
        $this->conn->insert('sand_system_login_log', [
            'user_id' => $userId,
            'username_input' => $username,
            'succeeded' => $succeeded,
            'reason' => $reason,
            'ip' => $ip,
            'location' => '测试地点',
            'device_label' => 'PHPUnit',
            'user_agent' => 'PHPUnit/Test',
            'login_time' => $loginTime,
        ], [
            'succeeded' => Types::BOOLEAN,
        ]);
    }

    /** @param array<string, mixed>|null $changes */
    private function insertAuditLog(
        string $module,
        string $actionText,
        string $targetType,
        string $targetId,
        string $targetLabel,
        bool $succeeded,
        ?array $changes,
        ?string $ip,
        string $createTime,
    ): void {
        $this->conn->insert('sand_system_audit_log', [
            'actor_type' => 'user',
            'actor_id' => null,
            'actor_name' => '测试管理员',
            'module' => $module,
            'action' => 'update',
            'action_text' => $actionText,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_label' => $targetLabel,
            'succeeded' => $succeeded,
            'changes' => $changes === null ? null : json_encode($changes, JSON_UNESCAPED_UNICODE),
            'ip' => $ip,
            'location' => '测试地点',
            'device_label' => 'PHPUnit',
            'request_id' => 'req-' . $module . '-' . $createTime,
            'create_time' => $createTime,
        ], [
            'succeeded' => Types::BOOLEAN,
        ]);
    }
}
