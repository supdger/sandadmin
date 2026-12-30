<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Mcp\CallContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\OrgController;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Infra\Mcp\Biz\BizDispatch;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

#[Group('security')]
final class RbacSecurityTest extends SecurityCase
{
    public function testVerticalGateForbidden(): void
    {
        $deptId = $this->addDept('安测竖向权限部');
        $roleId = $this->addRole('安测只读角色', 'all');
        $this->grant($roleId, PermissionRegistry::USER_INDEX);
        $readerId = $this->addUser($deptId, '13800121001', '安测只读账号');
        $this->attachRole($readerId, $roleId);
        $reader = $this->actorFor($readerId);
        $kernel = $this->kernelWith($reader);
        $controller = new OrgController();
        $method = new \ReflectionMethod($controller, 'permit');
        $method->setAccessible(true);
        $request = new Request("GET /api/admin/v1/users HTTP/1.1\r\nHost: localhost\r\n\r\n");

        foreach ([PermissionRegistry::USER_CREATE, PermissionRegistry::ROLE_CREATE, PermissionRegistry::MENU_CREATE] as $permission) {
            try {
                $method->invoke($controller, $kernel, $request, $permission, 'req-sec-vertical');
                self::fail('只读角色不能调用高权限写接口：' . $permission);
            } catch (OrgException $error) {
                self::assertSame(403, $error->status);
                self::assertSame('PERMISSION_DENIED', $error->errorCode);
            }
        }

        $allowed = $method->invoke($controller, $kernel, $request, PermissionRegistry::USER_INDEX, 'req-sec-vertical');
        self::assertInstanceOf(OrgActor::class, $allowed);
    }

    public function testRealHttpEntryAllowsAuthorizedAndDeniesEscalationWithAudit(): void
    {
        $this->ensureHttpServer();
        $deptId = $this->addDept('安测 HTTP 部');
        $managerRoleId = $this->addRole('安测 HTTP 管理员', 'all');
        foreach ([PermissionRegistry::USER_INDEX, PermissionRegistry::USER_RESET_PASSWORD] as $permission) {
            $this->grant($managerRoleId, $permission);
        }
        $readerRoleId = $this->addRole('安测 HTTP 只读', 'all');
        $this->grant($readerRoleId, PermissionRegistry::USER_INDEX);
        $lowRoleId = $this->addRole('安测 HTTP 低权角色', 'self');
        $highRoleId = $this->addRole('安测 HTTP 高权角色', 'self');
        $this->grant($highRoleId, PermissionRegistry::USER_DELETE);
        $managerId = $this->addUser($deptId, '13800122001', '安测 HTTP 管理员');
        $readerId = $this->addUser($deptId, '13800122002', '安测 HTTP 只读');
        $lowTargetId = $this->addUser($deptId, '13800122003', '安测 HTTP 低权目标');
        $highTargetId = $this->addUser($deptId, '13800122004', '安测 HTTP 高权目标');
        $this->attachRole($managerId, $managerRoleId);
        $this->attachRole($readerId, $readerRoleId);
        $this->attachRole($lowTargetId, $lowRoleId);
        $this->attachRole($highTargetId, $highRoleId);
        $managerSession = $this->addSessionWithToken($managerId, true);
        $readerSession = $this->addSessionWithToken($readerId);
        $password = 'X7tq9Vh2mZ';

        $allowed = $this->httpJson('POST', '/api/admin/v1/users/' . $lowTargetId . '/reset-password', $managerSession['token'], ['password' => $password]);
        self::assertSame(200, $allowed['status']);

        $vertical = $this->httpJson('POST', '/api/admin/v1/users/' . $lowTargetId . '/reset-password', $readerSession['token'], ['password' => $password]);
        self::assertSame(403, $vertical['status']);
        self::assertSame('PERMISSION_DENIED', $vertical['body']['code'] ?? null);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'security\' AND action = \'permission-denied\' AND succeeded = false'
            . ' AND target_id = ?',
            [PermissionRegistry::USER_RESET_PASSWORD],
        )));

        $beforeHash = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$highTargetId]);
        $denied = $this->httpJson('POST', '/api/admin/v1/users/' . $highTargetId . '/reset-password', $managerSession['token'], ['password' => $password]);
        self::assertSame(403, $denied['status']);
        self::assertSame('PERMISSION_DENIED', $denied['body']['code'] ?? null);
        self::assertSame($beforeHash, $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$highTargetId]));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'reset-password\' AND target_id = ? AND succeeded = false',
            [(string) $highTargetId],
        )));
    }

    public function testRealHttpSuperWriteRequiresAndAcceptsSudo(): void
    {
        $this->ensureHttpServer();
        $deptId = $this->addDept('安测 HTTP sudo 部');
        $superRoleId = $this->addRole('安测 HTTP sudo 超管角色', 'all', true);
        $operatorId = $this->addUser($deptId, '13800122201', '安测 HTTP sudo 操作超管', true);
        $targetId = $this->addUser($deptId, '13800122202', '安测 HTTP sudo 目标超管', true);
        $this->attachRole($operatorId, $superRoleId, true);
        $this->attachRole($targetId, $superRoleId, true);
        $session = $this->addSessionWithToken($operatorId, false);
        $password = 'X7tq9Vh2mZ';

        $missing = $this->httpJson('POST', '/api/admin/v1/users/' . $targetId . '/reset-password', $session['token'], ['password' => $password]);
        self::assertSame(403, $missing['status']);
        self::assertSame('SUDO_REQUIRED', $missing['body']['code'] ?? null);

        $bad = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $session['token'], ['password' => 'wrong-password']);
        self::assertSame(401, $bad['status']);
        self::assertSame('CREDENTIAL_INVALID', $bad['body']['code'] ?? null);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'auth\' AND action = \'sudo\' AND succeeded = false'
        )));

        $confirmed = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $session['token'], ['password' => self::PASSWORD]);
        self::assertSame(200, $confirmed['status']);
        $sudoUntil = $this->conn->fetchOne('SELECT sudo_until_time FROM sand_system_session WHERE id = ?', [$session['id']]);
        self::assertNotNull($sudoUntil);

        $allowed = $this->httpJson('POST', '/api/admin/v1/users/' . $targetId . '/reset-password', $session['token'], ['password' => $password]);
        self::assertSame(200, $allowed['status']);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'reset-password\' AND target_id = ? AND succeeded = true',
            [(string) $targetId],
        )));

        $expiredSession = $this->addSessionWithToken($operatorId);
        $this->conn->update('sand_system_session', [
            'create_time' => gmdate('Y-m-d H:i:s', time() - 7200),
            'expire_time' => gmdate('Y-m-d H:i:s', time() - 3600),
        ], ['id' => $expiredSession['id']]);
        $expired = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $expiredSession['token'], ['password' => self::PASSWORD]);
        self::assertSame(401, $expired['status']);
        self::assertSame('SESSION_EXPIRED', $expired['body']['code'] ?? null);

        $malformed = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', 'not-a-session-token', ['password' => self::PASSWORD]);
        self::assertSame(401, $malformed['status']);
        self::assertSame('UNAUTHENTICATED', $malformed['body']['code'] ?? null);
    }

    public function testRealHttpAdminTierGrantRequiresSudoAndConfirm(): void
    {
        $this->ensureHttpServer();
        $deptId = $this->addDept('安测 HTTP 建号部');
        $superRoleId = $this->addRole('安测 HTTP 建号超管角色', 'all', true);
        $adminRoleId = $this->addRole('安测 HTTP 建号高危角色', 'self');
        $this->grant($adminRoleId, PermissionRegistry::USER_CREATE);
        $plainRoleId = $this->addRole('安测 HTTP 建号普通角色', 'self');
        $this->grant($plainRoleId, PermissionRegistry::USER_INDEX);
        $operatorId = $this->addUser($deptId, '13800122301', '安测建号超管', true);
        $this->attachRole($operatorId, $superRoleId, true);
        $session = $this->addSessionWithToken($operatorId);
        $body = static fn (int $roleId, string $phone): array => [
            'nickname' => '安测新账号',
            'phone' => $phone,
            'password' => 'X7tq9Vh2mZ',
            'dept_id' => (string) $deptId,
            'role_ids' => [(string) $roleId],
        ];
        $counts = fn (): array => [
            OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_user')),
            OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_user_role')),
        ];
        $setSudo = fn (int $offset): int|string => $this->conn->update(
            'sand_system_session',
            ['sudo_until_time' => gmdate('Y-m-d H:i:s', time() + $offset)],
            ['id' => $session['id']],
        );

        $plain = $this->httpJson('POST', '/api/admin/v1/users', $session['token'], $body($plainRoleId, '13800122302'));
        self::assertSame(200, $plain['status']);

        $before = $counts();
        foreach ([$superRoleId => '13800122303', $adminRoleId => '13800122304'] as $roleId => $phone) {
            foreach ([[null, true], [-600, true], [600, false]] as [$offset, $confirm]) {
                if ($offset !== null) {
                    $setSudo($offset);
                }
                $denied = $this->httpJson('POST', '/api/admin/v1/users', $session['token'], $body($roleId, $phone) + ($confirm ? ['confirm' => true] : []));
                self::assertSame(403, $denied['status']);
                self::assertSame('SUDO_REQUIRED', $denied['body']['code'] ?? null);
            }
            $this->conn->update('sand_system_session', ['sudo_until_time' => null], ['id' => $session['id']]);
        }
        self::assertSame($before, $counts());

        $setSudo(600);
        foreach ([$superRoleId => '13800122303', $adminRoleId => '13800122304'] as $roleId => $phone) {
            $allowed = $this->httpJson('POST', '/api/admin/v1/users', $session['token'], $body($roleId, $phone) + ['confirm' => true]);
            self::assertSame(200, $allowed['status']);
        }
        self::assertSame([$before[0] + 2, $before[1] + 2], $counts());
    }

    public function testSudoConfirmAccountLimited(): void
    {
        $this->ensureHttpServer();
        $deptId = $this->addDept('安测 sudo 限流部');
        $operatorId = $this->addUser($deptId, '13800121803', '安测 sudo 限流账号', true);
        $session = $this->addSessionWithToken($operatorId);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $wrong = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $session['token'], ['password' => 'WrongPass' . $attempt]);
            self::assertSame(401, $wrong['status']);
            self::assertSame('CREDENTIAL_INVALID', $wrong['body']['code'] ?? null);
        }

        $limited = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $session['token'], ['password' => 'WrongPass11']);
        self::assertSame(429, $limited['status']);
        self::assertSame('RATE_LIMITED', $limited['body']['code'] ?? null);

        $correct = $this->httpJson('POST', '/api/admin/v1/sudo/confirm', $session['token'], ['password' => self::PASSWORD]);
        self::assertSame(429, $correct['status']);
        self::assertSame('RATE_LIMITED', $correct['body']['code'] ?? null);
    }

    public function testDeptScopeEnforced(): void
    {
        $rootId = $this->addDept('安测总部');
        $childId = $this->addDept('安测分部', $rootId);
        $outsideId = $this->addDept('安测外部');
        $roleId = $this->addRole('安测部门管理员', 'dept_and_child');
        foreach ([PermissionRegistry::USER_INDEX, PermissionRegistry::USER_UPDATE, PermissionRegistry::USER_CREATE] as $permission) {
            $this->grant($roleId, $permission);
        }
        $leadId = $this->addUser($rootId, '13800121101', '安测部门经理');
        $insideId = $this->addUser($childId, '13800121102', '安测分部队员');
        $outsideUserId = $this->addUser($outsideId, '13800121103', '安测外部队员');
        $this->attachRole($leadId, $roleId);
        $this->attachRole($insideId, $roleId);
        $this->attachRole($outsideUserId, $roleId);
        $lead = $this->actorFor($leadId);

        $page = $this->kernel->users->search(['page_size' => 20], $lead);
        $ids = array_map(static fn (array $item): string => OrgSql::str($item['id'] ?? ''), $page['items']);
        self::assertContains((string) $leadId, $ids);
        self::assertContains((string) $insideId, $ids);
        self::assertNotContains((string) $outsideUserId, $ids);
        self::assertSame(2, $page['total']);

        $this->kernel->users->show($insideId, $lead);
        try {
            $this->kernel->users->show($outsideUserId, $lead);
            self::fail('跨部门读取必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }

        $body = [
            'nickname' => '安测外部改名',
            'phone' => '13800121103',
            'dept_id' => $outsideId,
            'role_ids' => [$roleId],
        ];
        try {
            $this->kernel->users->update($outsideUserId, $body, $lead, 'req-sec-outside', '127.0.0.1', 'phpunit');
            self::fail('跨部门修改必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }

        $move = [
            'nickname' => '安测分部队员',
            'phone' => '13800121102',
            'dept_id' => $outsideId,
            'role_ids' => [$roleId],
        ];
        try {
            $this->kernel->users->update($insideId, $move, $lead, 'req-sec-move', '127.0.0.1', 'phpunit');
            self::fail('不能把用户移出自己数据范围');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testMcpDisableCheckHonorsActorDeptScope(): void
    {
        $rootId = $this->addDept('安测 MCP 总部');
        $outsideId = $this->addDept('安测 MCP 外部');
        $roleId = $this->addRole('安测 MCP 部门管理员', 'dept_and_child');
        $this->grant($roleId, PermissionRegistry::USER_UPDATE);
        $leadId = $this->addUser($rootId, '13800121104', '安测 MCP 部门经理');
        $outsideUserId = $this->addUser($outsideId, '13800121105', '安测 MCP 外部账号');
        $this->attachRole($leadId, $roleId);
        $lead = $this->actorFor($leadId);

        try {
            BizDispatch::call(
                $this->kernel,
                $lead,
                'users_disable_check',
                ['user_id' => (string) $outsideUserId],
                new CallContext('req-sec-mcp-disable-check', '127.0.0.1', 'phpunit'),
            );
            self::fail('MCP 停用检查不能泄露数据范围外账号');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testRoleEscalationDenied(): void
    {
        $deptId = $this->addDept('安测授权部');
        $leadRoleId = $this->addRole('安测授权员', 'all');
        foreach ([
            PermissionRegistry::USER_INDEX,
            PermissionRegistry::USER_CREATE,
            PermissionRegistry::USER_UPDATE,
            PermissionRegistry::USER_ASSIGN_ROLE,
            PermissionRegistry::USER_RESET_PASSWORD,
        ] as $permission) {
            $this->grant($leadRoleId, $permission);
        }
        $highRoleId = $this->addRole('安测高权角色', 'self');
        $this->grant($highRoleId, PermissionRegistry::USER_DELETE);
        $offRoleId = $this->addRole('安测停用高权角色', 'self', false, 2);
        $this->grant($offRoleId, PermissionRegistry::USER_DELETE);
        $superRoleId = $this->addRole('安测超管角色', 'all', true);
        $leadId = $this->addUser($deptId, '13800121201', '安测授权管理员');
        $targetId = $this->addUser($deptId, '13800121202', '安测授权目标');
        $this->attachRole($leadId, $leadRoleId);
        $lead = $this->actorFor($leadId);

        try {
            $this->kernel->users->assignRoles($targetId, [$highRoleId], $lead, 'req-sec-high', '127.0.0.1', 'phpunit');
            self::fail('不能授出操作人没有的权限');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->assignRoles($targetId, [$superRoleId], $lead, 'req-sec-super', '127.0.0.1', 'phpunit');
            self::fail('非超管不能授出超管角色');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->assignRoles($targetId, [$offRoleId], $lead, 'req-sec-disabled-high', '127.0.0.1', 'phpunit');
            self::fail('停用角色也不能绕过权限边界');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->create([
                'nickname' => '安测提权新人',
                'phone' => '13800121203',
                'password' => self::PASSWORD,
                'dept_id' => $deptId,
                'role_ids' => [$highRoleId],
            ], $lead, 'req-sec-create-high', '127.0.0.1', 'phpunit');
            self::fail('不能创建高过操作人权限的账号');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }

        $this->attachRole($targetId, $highRoleId);
        try {
            $this->kernel->users->resetPassword($targetId, 'Another123', $lead, 'req-sec-reset-high', '127.0.0.1', 'phpunit');
            self::fail('同范围内也不能重置权限更高账号的密码');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->update($targetId, [
                'nickname' => '安测授权目标改名',
                'phone' => '13800121202',
                'dept_id' => $deptId,
                'role_ids' => [$highRoleId],
            ], $lead, 'req-sec-edit-high', '127.0.0.1', 'phpunit');
            self::fail('同范围内也不能修改权限更高账号');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame('安测授权目标', $this->conn->fetchOne('SELECT nickname FROM sand_system_user WHERE id = ?', [$targetId]));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'reset-password\' AND target_id = ? AND succeeded = false'
            . ' AND request_id = \'req-sec-reset-high\'',
            [(string) $targetId],
        )));
    }

    public function testSuperAccountsProtected(): void
    {
        $deptId = $this->addDept('安测超管部');
        $superRoleId = $this->addRole('安测超管持有角色', 'all', true);
        $ordinaryRoleId = $this->addRole('安测普通管理角色', 'all');
        foreach ([PermissionRegistry::USER_UPDATE, PermissionRegistry::USER_RESET_PASSWORD, PermissionRegistry::USER_DELETE, PermissionRegistry::USER_ASSIGN_ROLE] as $permission) {
            $this->grant($ordinaryRoleId, $permission);
        }
        $superId = $this->addUser($deptId, '13800121301', '安测超级管理员', true);
        $secondSuperId = $this->addUser($deptId, '13800121302', '安测第二超管', true);
        $ordinaryId = $this->addUser($deptId, '13800121303', '安测普通管理员');
        $this->attachRole($superId, $superRoleId, true);
        $this->attachRole($secondSuperId, $superRoleId, true);
        $this->attachRole($ordinaryId, $ordinaryRoleId);
        $ordinary = $this->actorFor($ordinaryId);
        $super = $this->actorFor($superId);

        try {
            $this->kernel->users->resetPassword($superId, 'Another123', $ordinary, 'req-sec-reset-super', '127.0.0.1', 'phpunit');
            self::fail('普通管理员不能重置超管密码');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->setStatus($superId, 2, $super, 'req-sec-self-disable', '127.0.0.1', 'phpunit');
            self::fail('超管不能停用自己');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
        try {
            $this->kernel->users->remove($secondSuperId, $super, 'req-sec-delete-super', '127.0.0.1', 'phpunit');
            self::fail('超管账号不能删除');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
        try {
            $this->kernel->users->assignRoles($superId, [$ordinaryRoleId], $super, 'req-sec-demote-self', '127.0.0.1', 'phpunit');
            self::fail('超管不能自行降权');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
    }

    public function testSuperHighRiskWriteRequiresSessionSudo(): void
    {
        $deptId = $this->addDept('安测 sudo 部');
        $superRoleId = $this->addRole('安测 sudo 超管角色', 'all', true);
        $operatorId = $this->addUser($deptId, '13800121801', '安测 sudo 操作超管', true);
        $targetId = $this->addUser($deptId, '13800121802', '安测 sudo 目标超管', true);
        $this->attachRole($operatorId, $superRoleId, true);
        $this->attachRole($targetId, $superRoleId, true);
        $operator = $this->actorFor($operatorId);

        try {
            $this->kernel->users->resetPassword($targetId, 'Another123', $operator, 'req-sec-sudo-missing', '127.0.0.1', 'phpunit');
            self::fail('超管高危写没有 sudo 必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'reset-password\' AND target_id = ? AND succeeded = false'
            . ' AND request_id = \'req-sec-sudo-missing\'',
            [(string) $targetId],
        )));

        $sessionId = $this->addSession($operatorId, true);
        $sudoOperator = $this->actorForWithSession($operatorId, $sessionId);
        $this->kernel->users->resetPassword($targetId, 'Another123', $sudoOperator, 'req-sec-sudo-ok', '127.0.0.1', 'phpunit');
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'reset-password\' AND target_id = ? AND succeeded = true'
            . ' AND request_id = \'req-sec-sudo-ok\'',
            [(string) $targetId],
        )));
    }

    public function testRoleCopyCannotBypassPermissionBoundary(): void
    {
        $deptId = $this->addDept('安测复制角色部');
        $leadRoleId = $this->addRole('安测复制管理员', 'all');
        foreach ([PermissionRegistry::ROLE_CREATE, PermissionRegistry::USER_INDEX] as $permission) {
            $this->grant($leadRoleId, $permission);
        }
        $highRoleId = $this->addRole('安测复制高权来源', 'self');
        $this->grant($highRoleId, PermissionRegistry::USER_DELETE);
        $safeRoleId = $this->addRole('安测复制安全来源', 'self');
        $this->grant($safeRoleId, PermissionRegistry::USER_INDEX);
        $leadId = $this->addUser($deptId, '13800122301', '安测复制操作员');
        $this->attachRole($leadId, $leadRoleId);
        $lead = $this->actorFor($leadId);

        try {
            $this->kernel->roles->copy($highRoleId, ['name' => '安测复制高权副本'], $lead, 'req-sec-copy-high', '127.0.0.1', 'phpunit');
            self::fail('复制角色不能绕过权限边界');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'role\' AND action = \'create\' AND target_id = ? AND succeeded = false'
            . ' AND request_id = \'req-sec-copy-high\'',
            [(string) $highRoleId],
        )));

        $copied = $this->kernel->roles->copy($safeRoleId, ['name' => '安测复制安全副本'], $lead, 'req-sec-copy-safe', '127.0.0.1', 'phpunit');
        self::assertSame('安测复制安全副本', $copied['name'] ?? null);
    }

    public function testExportAuditFailureRollsBackRowsAndDeletesFile(): void
    {
        $driver = (string) ($this->conn->getParams()['driver'] ?? '');
        if ($driver === 'pdo_mysql') {
            $this->conn->executeStatement(
                'CREATE TRIGGER sand_fail_export_audit BEFORE INSERT ON sand_system_audit_log'
                . ' FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'forced audit failure\''
            );
        } else {
            $this->conn->executeStatement(
                'CREATE OR REPLACE FUNCTION sand_fail_export_audit() RETURNS trigger AS $$'
                . ' BEGIN RAISE EXCEPTION \'forced audit failure\'; END;'
                . ' $$ LANGUAGE plpgsql'
            );
            $this->conn->executeStatement(
                'CREATE TRIGGER sand_fail_export_audit BEFORE INSERT ON sand_system_audit_log'
                . ' FOR EACH ROW EXECUTE FUNCTION sand_fail_export_audit()'
            );
        }
        $root = sys_get_temp_dir() . '/sandadmin-security-export-' . getmypid();
        $previousRoot = getenv('SAND_FILE_ROOT');
        putenv('SAND_FILE_ROOT=' . $root);
        try {
            $deptId = $this->addDept('安测导出部');
            $roleId = $this->addRole('安测导出角色', 'all');
            $this->grant($roleId, PermissionRegistry::USER_EXPORT);
            $userId = $this->addUser($deptId, '13800122101', '安测导出操作员');
            $this->attachRole($userId, $roleId);
            $sessionId = $this->addSession($userId, true);
            $actor = $this->actorForWithSession($userId, $sessionId);
            try {
                $this->kernel->users->export([], $actor, 'req-sec-export-audit-fail', '127.0.0.1', 'phpunit');
                self::fail('审计写入失败时导出必须整体失败');
            } catch (\Throwable $error) {
                self::assertNotSame('', $error->getMessage());
            }
        } finally {
            if ($driver === 'pdo_mysql') {
                $this->conn->executeStatement('DROP TRIGGER IF EXISTS sand_fail_export_audit');
            } else {
                $this->conn->executeStatement('DROP TRIGGER IF EXISTS sand_fail_export_audit ON sand_system_audit_log');
                $this->conn->executeStatement('DROP FUNCTION IF EXISTS sand_fail_export_audit()');
            }
            if (is_string($previousRoot) && $previousRoot !== '') {
                putenv('SAND_FILE_ROOT=' . $previousRoot);
            } else {
                putenv('SAND_FILE_ROOT');
            }
        }

        self::assertSame(0, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_task_run')));
        self::assertSame(0, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_file')));
        $files = is_dir($root) ? glob($root . '/*') : [];
        self::assertSame([], is_array($files) ? $files : []);
    }

    public function testRoleDeleteReplacementChecksEveryAffectedUser(): void
    {
        $deptId = $this->addDept('安测换角部');
        $leadRoleId = $this->addRole('安测换角管理员', 'all');
        foreach ([PermissionRegistry::ROLE_DELETE, PermissionRegistry::USER_INDEX] as $permission) {
            $this->grant($leadRoleId, $permission);
        }
        $oldRoleId = $this->addRole('安测待删角色', 'self');
        $highReplacementId = $this->addRole('安测高权替换角色', 'self');
        $this->grant($highReplacementId, PermissionRegistry::USER_DELETE);
        $safeReplacementId = $this->addRole('安测安全替换角色', 'self');
        $this->grant($safeReplacementId, PermissionRegistry::USER_INDEX);
        $leadId = $this->addUser($deptId, '13800121901', '安测换角管理员');
        $targetId = $this->addUser($deptId, '13800121902', '安测换角目标');
        $this->attachRole($leadId, $leadRoleId);
        $this->attachRole($targetId, $oldRoleId);
        $lead = $this->actorFor($leadId);

        try {
            $this->kernel->roles->remove($oldRoleId, $highReplacementId, $lead, 'req-sec-replace-high', '127.0.0.1', 'phpunit');
            self::fail('删除角色时不能越权换成高权限角色');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE id = ?', [$oldRoleId])));
        self::assertSame($oldRoleId, OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$targetId])));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'role\' AND action = \'delete\' AND target_id = ? AND succeeded = false'
            . ' AND request_id = \'req-sec-replace-high\'',
            [(string) $oldRoleId],
        )));

        $removed = $this->kernel->roles->remove($oldRoleId, $safeReplacementId, $lead, 'req-sec-replace-ok', '127.0.0.1', 'phpunit');
        self::assertSame(1, $removed['moved_count']);
        self::assertSame($safeReplacementId, OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$targetId])));
    }

    public function testRoleLockoutBlocked(): void
    {
        $deptId = $this->addDept('安测锁死部');
        $roleId = $this->addRole('安测权限管理员', 'all');
        foreach ([PermissionRegistry::ROLE_PERMISSION_UPDATE, PermissionRegistry::USER_INDEX] as $permission) {
            $this->grant($roleId, $permission);
        }
        $userId = $this->addUser($deptId, '13800121401', '安测权限管理员');
        $this->attachRole($userId, $roleId);
        $actor = $this->actorFor($userId);

        try {
            $this->kernel->roles->savePermissions($roleId, [
                'data_scope' => 'all',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $actor, 'req-sec-lockout', '127.0.0.1', 'phpunit');
            self::fail('不能清空自己的权限管理入口');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SELF_LOCKOUT', $error->errorCode);
        }
    }

    public function testUnchangedHigherRolesStillBlockProfileEdit(): void
    {
        $deptId = $this->addDept('安测资料部');
        $leadRoleId = $this->addRole('安测资料管理员', 'all');
        $this->grant($leadRoleId, PermissionRegistry::USER_UPDATE);
        $highRoleId = $this->addRole('安测保留高权角色', 'self');
        $this->grant($highRoleId, PermissionRegistry::USER_DELETE);
        $leadId = $this->addUser($deptId, '13800121501', '安测资料管理员');
        $targetId = $this->addUser($deptId, '13800121502', '安测资料目标');
        $this->attachRole($leadId, $leadRoleId);
        $this->attachRole($targetId, $highRoleId);
        $lead = $this->actorFor($leadId);

        try {
            $this->kernel->users->update($targetId, [
                'nickname' => '安测资料目标改名',
                'phone' => '13800121502',
                'dept_id' => $deptId,
                'role_ids' => [$highRoleId],
            ], $lead, 'req-sec-unchanged-roles', '127.0.0.1', 'phpunit');
            self::fail('角色不变也不能修改权限高于自己的账号');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame('安测资料目标', $this->conn->fetchOne('SELECT nickname FROM sand_system_user WHERE id = ?', [$targetId]));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log'
            . ' WHERE module = \'user\' AND action = \'update\' AND target_id = ? AND succeeded = false AND request_id = \'req-sec-unchanged-roles\'',
            [(string) $targetId],
        )));
    }

    public function testDeptMoveRechecksUnchangedRoles(): void
    {
        $startDeptId = $this->addDept('安测移动起点');
        $targetDeptId = $this->addDept('安测移动目标');
        $this->addDept('安测移动目标下级', $targetDeptId);
        $leadRoleId = $this->addRole('安测移动管理员', 'custom');
        $this->grant($leadRoleId, PermissionRegistry::USER_UPDATE);
        foreach ([$startDeptId, $targetDeptId] as $deptId) {
            $this->conn->insert('sand_system_role_dept', ['role_id' => $leadRoleId, 'dept_id' => $deptId]);
        }
        $treeRoleId = $this->addRole('安测部门树角色', 'dept_and_child');
        $leadId = $this->addUser($startDeptId, '13800121701', '安测移动管理员');
        $targetId = $this->addUser($startDeptId, '13800121702', '安测移动目标用户');
        $this->attachRole($leadId, $leadRoleId);
        $this->attachRole($targetId, $treeRoleId);
        $lead = $this->actorFor($leadId);

        try {
            $this->kernel->users->update($targetId, [
                'nickname' => '安测移动目标用户',
                'phone' => '13800121702',
                'dept_id' => $targetDeptId,
                'role_ids' => [$treeRoleId],
            ], $lead, 'req-sec-move-recheck', '127.0.0.1', 'phpunit');
            self::fail('部门移动不能让部门树角色扩到操作者不可见下级');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE id = ? AND dept_id = ?',
            [$targetId, $startDeptId],
        )));
    }

    public function testRoleScopeExpansionDenied(): void
    {
        $rootId = $this->addDept('安测范围总部');
        $childId = $this->addDept('安测范围分部', $rootId);
        $outsideId = $this->addDept('安测范围外部');
        $leadRoleId = $this->addRole('安测范围管理员', 'dept_and_child');
        $this->grant($leadRoleId, PermissionRegistry::ROLE_PERMISSION_UPDATE);
        $managedRoleId = $this->addRole('安测被编辑角色', 'self');
        $leadId = $this->addUser($rootId, '13800121601', '安测范围管理员');
        $outsideUserId = $this->addUser($outsideId, '13800121602', '安测范围外部用户');
        $this->attachRole($leadId, $leadRoleId);
        $sessionId = $this->addSession($leadId, true);
        $lead = $this->actorForWithSession($leadId, $sessionId);

        foreach ([
            ['data_scope' => 'all', 'dept_ids' => []],
            ['data_scope' => 'custom', 'dept_ids' => [$outsideId]],
        ] as $input) {
            try {
                $this->kernel->roles->savePermissions($managedRoleId, [
                    'data_scope' => $input['data_scope'],
                    'dept_ids' => $input['dept_ids'],
                    'permission_codes' => [],
                    'base_version' => 1,
                ], $lead, 'req-sec-scope-denied', '127.0.0.1', 'phpunit');
                self::fail('不能保存超出操作者范围的数据范围');
            } catch (OrgException $error) {
                self::assertSame(403, $error->status);
            }
        }

        $saved = $this->kernel->roles->savePermissions($managedRoleId, [
            'data_scope' => 'custom',
            'dept_ids' => [$childId],
            'permission_codes' => [],
            'base_version' => 1,
        ], $lead, 'req-sec-scope-allowed', '127.0.0.1', 'phpunit');
        self::assertSame(0, $saved['affected_users']);

        $this->attachRole($outsideUserId, $managedRoleId);
        try {
            $this->kernel->roles->savePermissions($managedRoleId, [
                'data_scope' => 'dept_and_child',
                'dept_ids' => [],
                'permission_codes' => [],
                'base_version' => 2,
            ], $lead, 'req-sec-holder-scope', '127.0.0.1', 'phpunit');
            self::fail('已有外部持有人时不能扩大到部门树');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    private function kernelWith(OrgActor $actor): BizKernel
    {
        $base = $this->kernel;
        $principal = new class($actor) implements PrincipalProvider {
            public function __construct(private readonly OrgActor $actor)
            {
            }

            public function resolve(object $request): OrgActor
            {
                return $this->actor;
            }
        };

        return new BizKernel(
            $base->connection,
            $base->users,
            $base->depts,
            $base->roles,
            $base->posts,
            $base->dicts,
            $base->menus,
            $base->auditLogs,
            $principal,
        );
    }
}
