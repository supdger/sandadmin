<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Auth;

use Sandadmin\Infra\Auth\DatabaseSessionAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;

/** 密码定期更换：现读设置、过期进入强制改密、历史摘要防复用。 */
final class PasswordRotationTest extends OrgCase
{
    public function testExpiryMarksMustChangeAndAuthenticationSyncs(): void
    {
        $this->putSetting('security.password_rotation_enabled', true);
        $this->putSetting('security.password_expire_days', 1);
        $this->putSetting('security.password_history_count', 2);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018201', '轮换用户');
        $password = 'Aa1' . bin2hex(random_bytes(6));
        $this->conn->update('sand_system_user', [
            'username' => 'rotatea',
            'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'UPDATE sand_system_user SET password_changed_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(2, 'day') . ' WHERE id = ?',
            [$userId],
        );
        $policy = new PasswordPolicyService($this->conn);

        $shown = $policy->policy($userId);
        self::assertTrue($shown['rotation_enabled']);
        self::assertSame(1, $shown['expire_days']);
        self::assertSame(2, $shown['forbid_same_as_previous']);
        self::assertTrue($shown['password_expired']);

        $this->putSetting('security.password_expire_days', 3650);
        self::assertFalse($policy->policy($userId)['password_expired'], '同一服务对象必须现读设置，不能缓存');
        $this->putSetting('security.password_expire_days', 1);

        $token = bin2hex(random_bytes(32));
        $this->addSession($userId, $token);
        (new DatabaseSessionAuthenticator($this->conn))->authenticate($token);
        $row = $this->conn->fetchAssociative(
            'SELECT must_change_password, must_change_reason FROM sand_system_user WHERE id = ?',
            [$userId],
        );
        self::assertIsArray($row);
        self::assertTrue($this->truthy($row['must_change_password']));
        self::assertSame('expired', $row['must_change_reason']);
    }

    public function testRelaxingRotationClearsOnlyExpiredFlag(): void
    {
        $this->putSetting('security.password_rotation_enabled', true);
        $this->putSetting('security.password_expire_days', 1);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018204', '轮换用户');
        $this->conn->update('sand_system_user', ['username' => 'rotaterelax'], ['id' => $userId]);
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'UPDATE sand_system_user SET password_changed_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(2, 'day') . ' WHERE id = ?',
            [$userId],
        );
        $policy = new PasswordPolicyService($this->conn);
        self::assertTrue($policy->refreshExpiration($userId));

        $this->putSetting('security.password_expire_days', 3650);
        self::assertFalse($policy->refreshExpiration($userId));
        $row = $this->conn->fetchAssociative(
            'SELECT must_change_password, must_change_reason FROM sand_system_user WHERE id = ?',
            [$userId],
        );
        self::assertIsArray($row);
        self::assertFalse($this->truthy($row['must_change_password']));
        self::assertNull($row['must_change_reason']);
    }

    public function testPasswordChangeClearsExpiryAndWritesHistory(): void
    {
        $this->putSetting('security.password_rotation_enabled', true);
        $this->putSetting('security.password_expire_days', 1);
        $this->putSetting('security.password_history_count', 2);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018202', '轮换用户');
        $oldPassword = 'Aa1old' . bin2hex(random_bytes(5));
        $newPassword = 'Aa1new' . bin2hex(random_bytes(5));
        $this->conn->update('sand_system_user', [
            'username' => 'rotateb',
            'password_hash' => password_hash($oldPassword, PASSWORD_ARGON2ID),
            'must_change_password' => true,
            'must_change_reason' => 'expired',
        ], ['id' => $userId]);
        $service = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));

        $service->changePassword($userId, $oldPassword, $newPassword);

        $row = $this->conn->fetchAssociative(
            'SELECT must_change_password, must_change_reason, password_policy_tier FROM sand_system_user WHERE id = ?',
            [$userId],
        );
        self::assertIsArray($row);
        self::assertFalse($this->truthy($row['must_change_password']));
        self::assertNull($row['must_change_reason']);
        self::assertSame('normal', $row['password_policy_tier']);
        $hashes = $this->conn->fetchFirstColumn(
            'SELECT password_hash FROM sand_system_password_history WHERE user_id = ? ORDER BY create_time DESC, id DESC',
            [$userId],
        );
        self::assertCount(2, $hashes);
        $firstHash = $hashes[0] ?? null;
        $secondHash = $hashes[1] ?? null;
        self::assertIsString($firstHash);
        self::assertIsString($secondHash);
        self::assertTrue(password_verify($newPassword, $firstHash));
        self::assertTrue(password_verify($oldPassword, $secondHash));
    }

    public function testPreUpgradePasswordIsRejectedAfterFirstChange(): void
    {
        $this->putSetting('security.password_history_count', 2);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018205', '轮换用户');
        $firstPassword = 'Aa1first' . bin2hex(random_bytes(5));
        $secondPassword = 'Aa1second' . bin2hex(random_bytes(5));
        $this->conn->update('sand_system_user', [
            'username' => 'rotated',
            'password_hash' => password_hash($firstPassword, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $service = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));

        $service->changePassword($userId, $firstPassword, $secondPassword);
        try {
            $service->changePassword($userId, $secondPassword, $firstPassword);
            self::fail('升级前正在使用的密码也必须进入防复用历史');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey('new_password', $error->fields);
        }
    }

    public function testAdminResetRejectsHistoricalPassword(): void
    {
        $this->putSetting('security.password_history_count', 3);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018206', '轮换用户');
        $currentPassword = 'Aa1cur' . bin2hex(random_bytes(5));
        $historicalPassword = 'Aa1his' . bin2hex(random_bytes(5));
        $this->conn->update('sand_system_user', [
            'username' => 'rotatee',
            'password_hash' => password_hash($currentPassword, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $this->conn->insert('sand_system_password_history', [
            'id' => SnowflakeRuntime::next(),
            'user_id' => $userId,
            'password_hash' => password_hash($historicalPassword, PASSWORD_ARGON2ID),
        ]);
        $actorId = $this->addUser($deptId, '13800018207', '轮换管理员');
        $this->conn->update('sand_system_user', ['is_super' => true], ['id' => $actorId]);
        $service = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
        $actor = new OrgActor($actorId, '管理员', $deptId, true, []);

        try {
            $service->resetPassword($userId, $historicalPassword, $actor, 'test-request', null, null);
            self::fail('管理员重置也不能复用历史密码');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey('password', $error->fields);
        }
    }

    public function testSelfChangeRejectsHistoricalPassword(): void
    {
        $this->putSetting('security.password_history_count', 3);
        $deptId = $this->addDept('轮换部门');
        $userId = $this->addUser($deptId, '13800018203', '轮换用户');
        $currentPassword = 'Aa1cur' . bin2hex(random_bytes(5));
        $historicalPassword = 'Aa1his' . bin2hex(random_bytes(5));
        $this->conn->update('sand_system_user', [
            'username' => 'rotatec',
            'password_hash' => password_hash($currentPassword, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $this->conn->insert('sand_system_password_history', [
            'id' => SnowflakeRuntime::next(),
            'user_id' => $userId,
            'password_hash' => password_hash($historicalPassword, PASSWORD_ARGON2ID),
        ]);
        $service = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));

        try {
            $service->changePassword($userId, $currentPassword, $historicalPassword);
            self::fail('历史密码必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey('new_password', $error->fields);
        }
    }

    private function addSession(int $userId, string $token): void
    {
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (?, ?, \'password\', \'127.0.0.1\', CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(1, 'hour') . ')',
            [$userId, hash('sha256', $token)],
        );
    }

    private function putSetting(string $key, bool|int $value): void
    {
        $dialect = SqlDialect::fromConnection($this->conn);
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        $this->conn->executeStatement(
            'INSERT INTO sand_system_setting (' . $dialect->identifier('key') . ', value, group_code)'
            . ' VALUES (:key, ' . $dialect->jsonParameter(':value') . ', \'security\') '
            . $dialect->upsertClause(['key'], ['value' => null]),
            ['key' => $key, 'value' => $encoded],
        );
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
