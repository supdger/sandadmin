<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Result;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/** 记录持有人范围查询是否已经执行；查询先完成再等待，模拟未持锁时按过期名单通过。 */
final class ProbeConnection extends Connection
{
    private ?string $hitFile = null;

    private ?string $releaseFile = null;

    private bool $probePending = true;

    public function probeFiles(string $hitFile, string $releaseFile): void
    {
        $this->hitFile = $hitFile;
        $this->releaseFile = $releaseFile;
    }

    /** @param array<string, mixed> $params */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        if (!$this->probePending || $this->hitFile === null || $this->releaseFile === null
            || !str_contains($sql, 'SELECT DISTINCT u.dept_id FROM sand_system_user_role')) {
            return parent::executeQuery($sql, $params, $types, $qcp);
        }

        $this->probePending = false;
        $result = parent::executeQuery($sql, $params, $types, $qcp);
        file_put_contents($this->hitFile, '1', LOCK_EX);
        $deadline = microtime(true) + 5.0;
        while (!is_file($this->releaseFile) && microtime(true) < $deadline) {
            usleep(1000);
        }

        return $result;
    }
}

/** 在真正锁用户前先发出信号，让父进程确认删除流程还没碰角色行。 */
final class UserLockProbe extends Connection
{
    private ?string $hitFile = null;

    private bool $probePending = true;

    public function probeHitFile(string $hitFile): void
    {
        $this->hitFile = $hitFile;
    }

    /** @param array<string, mixed> $params */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        // MySQL 的组织写锁扫表加行锁，子进程会先停在那里，走不到按编号锁用户的语句。
        $userLockSql = SqlDialect::fromConnection($this)->isMysql()
            ? 'FROM sand_system_user WHERE is_super'
            : 'FROM sand_system_user WHERE id = :id AND delete_time IS NULL';
        if ($this->probePending && $this->hitFile !== null && str_contains($sql, $userLockSql)) {
            $this->probePending = false;
            file_put_contents($this->hitFile, '1', LOCK_EX);
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }
}

/** 角色授权变化会踢掉受影响会话，避免旧空闲分档继续放行。 */
final class RoleSessionRevocationTest extends OrgCase
{
    protected function setUp(): void
    {
        parent::setUp();
        IntegrationSnowflakeFactory::ensureRuntime();
    }

    public function testActiveSuperUserLockSerializesEitherCommitOrder(): void
    {
        $deptId = $this->addDept('超管锁部门');
        $first = $this->addUser($deptId, '13800018021', '第一名超管');
        $second = $this->addUser($deptId, '13800018022', '第二名超管');
        $dialect = SqlDialect::fromConnection($this->conn);
        foreach ([$first, $second] as $userId) {
            $this->conn->update('sand_system_user', ['is_super' => $dialect->booleanValue(true)], ['id' => $userId]);
        }

        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $other = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            foreach ([true, false] as $mainFirst) {
                $winner = $mainFirst ? $this->conn : $other;
                $loser = $mainFirst ? $other : $this->conn;
                $winner->beginTransaction();
                $this->lockActiveSupers($winner);
                $loser->beginTransaction();
                $this->shortLockTimeout($loser);
                $blocked = false;
                try {
                    $this->lockActiveSupers($loser);
                } catch (\Throwable) {
                    $blocked = true;
                }
                if ($loser->isTransactionActive()) {
                    $loser->rollBack();
                }
                $winner->commit();
                self::assertTrue($blocked, '并发第二条连接必须等第一条提交后才能重核活跃超管集合');

                $loser->beginTransaction();
                self::assertCount(2, $this->lockActiveSupers($loser));
                $loser->commit();
            }
        } finally {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    public function testSavePermissionsRechecksHoldersAfterRoleLock(): void
    {
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $rootDeptId = $this->addDept('角色锁范围总部');
        $outsideDeptId = $this->addDept('角色锁范围外部');
        $leadRoleId = $this->addRole('角色锁范围管理员', 'dept_and_child');
        $leadId = $this->addUser($rootDeptId, '13800018031', '角色锁范围管理员');
        $this->conn->insert('sand_system_user_role', ['user_id' => $leadId, 'role_id' => $leadRoleId]);
        $sessionId = $this->addSudoSession($leadId);
        $roleId = $this->addRole('角色锁目标', 'self');
        $outsideUserId = $this->addUser($outsideDeptId, '13800018032', '角色锁外部持有人');

        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $suffix = bin2hex(random_bytes(6));
        $startFile = sys_get_temp_dir() . '/sand-role-lock-start-' . $suffix;
        $hitFile = sys_get_temp_dir() . '/sand-role-lock-hit-' . $suffix;
        $releaseFile = sys_get_temp_dir() . '/sand-role-lock-release-' . $suffix;
        $this->conn->beginTransaction();
        $this->conn->fetchAssociative('SELECT id FROM sand_system_role WHERE id = ? FOR UPDATE', [$roleId]);
        $this->conn->insert('sand_system_user_role', ['user_id' => $outsideUserId, 'role_id' => $roleId]);

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('角色锁并发测试 fork 失败');
        }
        if ($pid === 0) {
            $code = 1;
            try {
                $params = DatabaseUrlParser::parse($url);
                $params['wrapperClass'] = ProbeConnection::class;
                $child = DriverManager::getConnection($params);
                $child->probeFiles($hitFile, $releaseFile);
                $roles = new RoleService($child, new OrgAudit($child), new OrgIdempotency(null));
                $actor = new OrgActor(
                    $leadId,
                    '角色锁范围管理员',
                    $rootDeptId,
                    false,
                    [PermissionRegistry::ROLE_PERMISSION_UPDATE],
                    $sessionId,
                );
                file_put_contents($startFile, '1', LOCK_EX);
                $roles->savePermissions($roleId, [
                    'data_scope' => 'dept_and_child',
                    'permission_codes' => [],
                    'base_version' => 1,
                ], $actor, 'req-role-lock-race', '127.0.0.1', 'phpunit');
                $code = 0;
            } catch (OrgException $error) {
                $code = $error->status === 403 ? 2 : 1;
            } catch (\Throwable) {
                $code = 1;
            }
            exit($code);
        }

        $started = false;
        $exitCode = null;
        try {
            $deadline = microtime(true) + 3.0;
            while (!is_file($startFile) && microtime(true) < $deadline) {
                usleep(1000);
            }
            $started = is_file($startFile);
            if ($started) {
                $deadline = microtime(true) + 1.0;
                while (!is_file($hitFile) && microtime(true) < $deadline) {
                    usleep(1000);
                }
            }
            if ($this->conn->isTransactionActive()) {
                $this->conn->commit();
            }
            file_put_contents($releaseFile, '1', LOCK_EX);
            $status = 0;
            pcntl_waitpid($pid, $status);
            if (is_int($status) && pcntl_wifexited($status)) {
                $exitCode = pcntl_wexitstatus($status);
            }
            $this->dropForkSharedConnection();
        } finally {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            foreach ([$startFile, $hitFile, $releaseFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        self::assertTrue($started, '子进程必须已进入角色权限保存');
        self::assertSame(2, $exitCode, '持锁后必须按最新持有人重新拒绝越界数据范围');
    }

    public function testRemoveLocksHoldersBeforeRoleRows(): void
    {
        if (!function_exists('pcntl_fork')) {
            throw new \RuntimeException('并发集成测试必须有 pcntl');
        }
        $deptId = $this->addDept('删角色锁序部门');
        $userId = $this->addUser($deptId, '13800018033', '删角色锁序成员');
        $roleId = $this->addRole('删角色锁序目标', 'self');
        $replacementRoleId = $this->addRole('删角色锁序替班', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $actor = $this->actor();

        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $suffix = bin2hex(random_bytes(6));
        $startFile = sys_get_temp_dir() . '/sand-role-remove-start-' . $suffix;
        $hitFile = sys_get_temp_dir() . '/sand-role-remove-hit-' . $suffix;
        $errorFile = sys_get_temp_dir() . '/sand-role-remove-error-' . $suffix;
        $this->conn->beginTransaction();
        $this->conn->fetchAssociative('SELECT id FROM sand_system_user WHERE id = ? FOR UPDATE', [$userId]);

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('删除角色锁序测试 fork 失败');
        }
        if ($pid === 0) {
            $code = 1;
            try {
                $params = DatabaseUrlParser::parse($url);
                $params['wrapperClass'] = UserLockProbe::class;
                $child = DriverManager::getConnection($params);
                $child->probeHitFile($hitFile);
                $roles = new RoleService($child, new OrgAudit($child), new OrgIdempotency(null));
                file_put_contents($startFile, '1', LOCK_EX);
                $roles->remove($roleId, $replacementRoleId, $actor, 'req-role-remove-lock-order', '127.0.0.1', 'phpunit');
                $code = 0;
            } catch (\Throwable $error) {
                file_put_contents($errorFile, $error::class . ': ' . $error->getMessage(), LOCK_EX);
            }
            exit($code);
        }

        $started = false;
        $userLockReached = false;
        $roleLockAcquired = false;
        $exitCode = null;
        try {
            $deadline = microtime(true) + 3.0;
            while (!is_file($startFile) && microtime(true) < $deadline) {
                usleep(1000);
            }
            $started = is_file($startFile);
            if ($started) {
                $deadline = microtime(true) + 3.0;
                while (!is_file($hitFile) && microtime(true) < $deadline) {
                    usleep(1000);
                }
                $userLockReached = is_file($hitFile);
            }
            if ($userLockReached) {
                $this->shortLockTimeout($this->conn);
                try {
                    $this->conn->fetchAssociative('SELECT id FROM sand_system_role WHERE id = ? FOR UPDATE', [$roleId]);
                    $roleLockAcquired = true;
                } catch (\Throwable) {
                    $roleLockAcquired = false;
                }
            }
            if ($this->conn->isTransactionActive()) {
                $this->conn->commit();
            }
            $status = 0;
            pcntl_waitpid($pid, $status);
            if (is_int($status) && pcntl_wifexited($status)) {
                $exitCode = pcntl_wexitstatus($status);
            }
            $this->dropForkSharedConnection();
        } finally {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            $childError = is_file($errorFile) ? (string) file_get_contents($errorFile) : '';
            foreach ([$startFile, $hitFile, $errorFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        self::assertTrue($started, '子进程必须已进入角色删除');
        self::assertTrue($userLockReached, '删除角色必须先尝试锁持有人用户行');
        self::assertTrue($roleLockAcquired, '删除角色等待用户行时不能先占住角色行');
        self::assertSame(0, $exitCode, '父连接释放后删除必须完成：' . $childError);
        self::assertSame(0, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE id = ?', [$roleId])));
    }

    /** fork 出的子进程退出时会关掉继承来的套接字，父进程下一次查询前必须重连。 */
    private function dropForkSharedConnection(): void
    {
        $this->conn->close();
    }

    /** @return list<array<string, mixed>> */
    private function lockActiveSupers(Connection $connection): array
    {
        return $connection->fetchAllAssociative(
            'SELECT id FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL ORDER BY id FOR UPDATE',
        );
    }

    private function shortLockTimeout(Connection $connection): void
    {
        if (SqlDialect::fromConnection($connection)->isMysql()) {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            return;
        }
        $connection->executeStatement("SET LOCAL lock_timeout = '150ms'");
    }

    public function testAssignRolesRevokesTargetSessions(): void
    {
        $deptId = $this->addDept('角色会话部门');
        $userId = $this->addUser($deptId, '13800018001', '被调角色用户');
        $otherId = $this->addUser($deptId, '13800018002', '无关用户');
        $roleId = $this->addRole('普通角色', 'self');
        $this->addSession($userId, 'assign-target-token');
        $this->addSession($otherId, 'assign-other-token');

        $this->users()->assignRoles($userId, [$roleId], $this->actor(), 'req-assign-role', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'assign-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
        self::assertNull($this->revokedReason($otherId, 'assign-other-token'));
    }

    public function testUserUpdateRevokesSessionsOnlyWhenRolesChange(): void
    {
        $deptId = $this->addDept('用户编辑部门');
        $userId = $this->addUser($deptId, '13800018005', '被编辑用户');
        $oldRoleId = $this->addRole('编辑前角色', 'self');
        $nextRoleId = $this->addRole('编辑后角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $oldRoleId]);
        $this->addSession($userId, 'update-role-token');

        $this->users()->update($userId, [
            'nickname' => '被编辑用户',
            'phone' => '13800018005',
            'dept_id' => $deptId,
            'role_ids' => [$nextRoleId],
        ], $this->actor(), 'req-update-role', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'update-role-token'));
        self::assertSame(2, $this->authzVersion($userId));

        $this->addSession($userId, 'update-profile-token');
        $this->users()->update($userId, [
            'nickname' => '被编辑用户改名',
            'phone' => '13800018005',
            'dept_id' => $deptId,
            'role_ids' => [$nextRoleId],
        ], $this->actor(), 'req-update-profile', '127.0.0.1', 'phpunit');

        self::assertNull($this->revokedReason($userId, 'update-profile-token'));
        self::assertSame(2, $this->authzVersion($userId));
    }

    public function testUserUpdateRoleChangeRequiresSudo(): void
    {
        $deptId = $this->addDept('用户换角色sudo部门');
        $userId = $this->addUser($deptId, '13800018007', '被换角色用户');
        $oldRoleId = $this->addRole('换角色前普通角色', 'self');
        $nextRoleId = $this->addRole('换角色后普通角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $oldRoleId]);

        $operatorDeptId = $this->addDept('未验证操作者部门');
        $operatorId = $this->addUser($operatorDeptId, '13800018008', '未验证操作者');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = true, is_admin = true WHERE id = ?', [$operatorId]);
        $operator = new OrgActor($operatorId, '未验证操作者', null, true, ['*']);

        try {
            $this->users()->update($userId, [
                'nickname' => '被换角色用户',
                'phone' => '13800018007',
                'dept_id' => $deptId,
                'role_ids' => [$nextRoleId],
            ], $operator, 'req-update-role-sudo-missing', '127.0.0.1', 'phpunit');
            self::fail('普通角色之间调整也必须先完成二次验证');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }

        self::assertSame([$oldRoleId], array_map(
            static fn (mixed $roleId): int => OrgSql::int($roleId),
            $this->conn->fetchFirstColumn(
                'SELECT role_id FROM sand_system_user_role WHERE user_id = ?',
                [$userId],
            ),
        ));
    }

    public function testSavePermissionsRevokesHolderSessions(): void
    {
        $deptId = $this->addDept('权限会话部门');
        $userId = $this->addUser($deptId, '13800018003', '角色持有人');
        $otherId = $this->addUser($deptId, '13800018004', '无关用户');
        $roleId = $this->addRole('权限角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->addSession($userId, 'permission-target-token');
        $this->addSession($otherId, 'permission-other-token');

        $result = $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_CREATE],
            'base_version' => 1,
            'confirm' => true,
        ], $this->actor(), 'req-save-permissions', '127.0.0.1', 'phpunit');

        self::assertSame(1, $result['affected_users']);
        self::assertSame('kicked', $this->revokedReason($userId, 'permission-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
        self::assertNull($this->revokedReason($otherId, 'permission-other-token'));
        self::assertSame(1, $this->authzVersion($otherId));
    }

    public function testSavePermissionsKeepsForeignLegacyGrantsAndDropsHiddenHostGrants(): void
    {
        $roleId = $this->addRole('历史授权角色', 'self');
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => 'plugin:legacy',
        ]);
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => PermissionRegistry::FILE_DELETE,
        ]);

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_CREATE],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-grants', '127.0.0.1', 'phpunit');

        $codes = $this->conn->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        );
        sort($codes);
        self::assertSame(['plugin:legacy', PermissionRegistry::USER_CREATE], $codes);
    }

    public function testSavePermissionsRejectsGrantOutsideActorPermissions(): void
    {
        $roleId = $this->addRole('受限授权角色', 'self');
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::ROLE_PERMISSION_UPDATE]);

        try {
            $this->roles()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::USER_CREATE],
                'base_version' => 1,
            ], $limitedActor, 'req-save-denied', '127.0.0.1', 'phpunit');
            $this->fail('操作人没有的权限不能授出');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        $audit = $this->conn->fetchAssociative(
            'SELECT succeeded, action_text FROM sand_system_audit_log WHERE request_id = ?',
            ['req-save-denied'],
        );
        self::assertIsArray($audit);
        self::assertTrue(in_array($audit['succeeded'], [false, 0, '0'], true));
        self::assertSame('拒绝了角色受限授权角色的越级权限保存', $audit['action_text']);

        $ownedDeptId = $this->addDept('受限授权部门');
        $ownedUserId = $this->addUser($ownedDeptId, '13800018007', '受限管理员');
        $ownedSessionId = $this->addSudoSession($ownedUserId);
        $ownedActor = new OrgActor($ownedUserId, '受限管理员', null, false, [
            PermissionRegistry::ROLE_PERMISSION_UPDATE,
            PermissionRegistry::USER_INDEX,
        ], $ownedSessionId);
        $result = $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $ownedActor, 'req-save-owned', '127.0.0.1', 'phpunit');

        self::assertSame(0, $result['affected_users']);
        self::assertSame(
            PermissionRegistry::USER_INDEX,
            $this->conn->fetchOne('SELECT permission_code FROM sand_system_role_permission WHERE role_id = ?', [$roleId]),
        );
    }

    public function testPermissionTreeHasNoHostAiEntries(): void
    {
        $tree = $this->roles()->permissionTree();
        foreach ($tree['items'] as $group) {
            self::assertContains($group['group_key'], ['org', 'system', 'data']);
            $menus = $group['menus'] ?? null;
            self::assertIsArray($menus);
            foreach ($menus as $menu) {
                self::assertIsArray($menu);
                $menuKey = $menu['menu_key'] ?? null;
                self::assertIsString($menuKey);
                self::assertStringStartsWith('system:', $menuKey);
                $actions = $menu['actions'] ?? null;
                self::assertIsArray($actions);
                foreach ($actions as $action) {
                    self::assertIsArray($action);
                    $code = $action['code'] ?? null;
                    self::assertIsString($code);
                    self::assertStringStartsWith('system:', $code);
                }
            }
        }
    }

    public function testSavePermissionsKeepsLegacyPluginGrants(): void
    {
        $roleId = $this->addRole('兼容授权角色', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'legacy_provider:page:read']);
        $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-permissions', '127.0.0.1', 'phpunit');

        $codes = $this->conn->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        );
        self::assertSame(['legacy_provider:page:read', 'sand_old:page:read', PermissionRegistry::USER_INDEX], $codes);
    }

    public function testSavePermissionsRejectsUnknownLegacyGrantNotAlreadyHeld(): void
    {
        $roleId = $this->addRole('新增旧码角色', 'self');

        try {
            $this->roles()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => ['sand_old:page:write'],
                'base_version' => 1,
            ], $this->actor(), 'req-save-unknown-legacy', '127.0.0.1', 'phpunit');
            self::fail('权限树外且角色原本没有的旧权限不能新增');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
    }

    public function testSetStatusRevokesHolderSessions(): void
    {
        $deptId = $this->addDept('角色启停部门');
        $userId = $this->addUser($deptId, '13800018006', '启停持有人');
        $roleId = $this->addRole('启停角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->addSession($userId, 'status-target-token');

        $this->roles()->setStatus($roleId, 2, $this->actor(), 'req-role-disable', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'status-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
    }

    public function testSavePermissionsRefreshesHolderAdminFlag(): void
    {
        $deptId = $this->addDept('管理员标记部门');
        $userId = $this->addUser($deptId, '13800018007', '管理员标记持有人');
        $roleId = $this->addRole('管理员标记角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);

        self::assertFalse($this->isAdmin($userId));
        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_CREATE],
            'base_version' => 1,
            'confirm' => true,
        ], $this->actor(), 'req-admin-flag-on', '127.0.0.1', 'phpunit');
        self::assertTrue($this->isAdmin($userId));

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 2,
            'confirm' => true,
        ], $this->actor(), 'req-admin-flag-off', '127.0.0.1', 'phpunit');
        self::assertFalse($this->isAdmin($userId));
    }

    public function testDisabledRoleDoesNotExposePermissionsInUserDetail(): void
    {
        $deptId = $this->addDept('停用角色权限部门');
        $userId = $this->addUser($deptId, '13800018008', '停用角色权限用户');
        $roleId = $this->addRole('停用权限角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);

        $before = $this->users()->show($userId);
        $beforePermissions = $before['permissions'];
        self::assertIsArray($beforePermissions);
        self::assertContains(PermissionRegistry::USER_CREATE, $beforePermissions);
        self::assertFalse($this->isAdmin($userId));

        $this->roles()->setStatus($roleId, 2, $this->actor(), 'req-disable-permission-role', '127.0.0.1', 'phpunit', true);
        $after = $this->users()->show($userId);
        $afterPermissions = $after['permissions'];
        self::assertIsArray($afterPermissions);
        self::assertNotContains(PermissionRegistry::USER_CREATE, $afterPermissions);
        self::assertFalse($this->isAdmin($userId));
    }

    public function testDisabledOrgItemsCannotBeNewlyAssignedButExistingCanRemain(): void
    {
        $deptId = $this->addDept('原停用部门');
        $otherDeptId = $this->addDept('新停用部门');
        $this->conn->insert('sand_system_post', ['name' => '原停用岗位']);
        $postId = (int) $this->conn->lastInsertId();
        $this->conn->insert('sand_system_post', ['name' => '新停用岗位']);
        $otherPostId = (int) $this->conn->lastInsertId();
        $userId = $this->addUser($deptId, '13800018009', '停用引用用户');
        $this->conn->executeStatement('UPDATE sand_system_user SET post_id = ? WHERE id = ?', [$postId, $userId]);
        $keptRoleId = $this->addRole('已挂停用角色', 'self');
        $otherRoleId = $this->addRole('未挂停用角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $keptRoleId]);
        foreach ([$deptId, $otherDeptId] as $id) {
            $this->conn->executeStatement('UPDATE sand_system_dept SET status = 2 WHERE id = ?', [$id]);
        }
        foreach ([$postId, $otherPostId] as $id) {
            $this->conn->executeStatement('UPDATE sand_system_post SET status = 2 WHERE id = ?', [$id]);
        }
        foreach ([$keptRoleId, $otherRoleId] as $id) {
            $this->conn->executeStatement('UPDATE sand_system_role SET status = 2 WHERE id = ?', [$id]);
        }

        $this->users()->update($userId, [
            'nickname' => '停用引用用户',
            'phone' => '13800018009',
            'dept_id' => $deptId,
            'post_id' => $postId,
            'role_ids' => [$keptRoleId],
        ], $this->actor(), 'req-keep-disabled-refs', '127.0.0.1', 'phpunit');

        foreach ([
            [['dept_id' => $otherDeptId], 'dept_id'],
            [['post_id' => $otherPostId], 'post_id'],
            [['role_ids' => [$keptRoleId, $otherRoleId]], 'role_ids'],
        ] as [$patch, $field]) {
            $body = [
                'nickname' => '停用引用用户',
                'phone' => '13800018009',
                'dept_id' => $deptId,
                'post_id' => $postId,
                'role_ids' => [$keptRoleId],
            ];
            foreach ($patch as $key => $value) {
                $body[$key] = $value;
            }
            try {
                $this->users()->update($userId, $body, $this->actor(), 'req-disabled-' . $field, '127.0.0.1', 'phpunit');
                self::fail('新分配停用组织项必须被拒绝');
            } catch (OrgException $error) {
                self::assertArrayHasKey($field, $error->fields);
            }
        }

        try {
            $this->users()->create([
                'nickname' => '新建停用引用',
                'phone' => '13800018010',
                'password' => 'Valid-Passw0rd!',
                'dept_id' => $deptId,
                'role_ids' => [$keptRoleId],
            ], $this->actor(), 'req-create-disabled-refs', '127.0.0.1', 'phpunit');
            self::fail('新建用户不能直接用停用部门或角色');
        } catch (OrgException $error) {
            self::assertArrayHasKey('dept_id', $error->fields);
        }
    }

    public function testSavePermissionsValidatesAndNormalizesCustomDepts(): void
    {
        $roleId = $this->addRole('数据范围校验角色', 'self');
        try {
            $this->roles()->savePermissions($roleId, [
                'data_scope' => 'custom',
                'dept_ids' => [999999],
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $this->actor(), 'req-missing-scope-dept', '127.0.0.1', 'phpunit');
            self::fail('指定部门不存在时必须按字段错误拒绝');
        } catch (OrgException $error) {
            self::assertArrayHasKey('dept_ids', $error->fields);
        }

        $deptId = $this->addDept('被忽略范围部门');
        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'dept_ids' => [$deptId],
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $this->actor(), 'req-ignore-scope-dept', '127.0.0.1', 'phpunit');
        self::assertSame([], $this->roleDeptIds($roleId));
    }

    public function testDeleteRoleRejectsDisabledReplacement(): void
    {
        $deptId = $this->addDept('删角色替班部门');
        $userId = $this->addUser($deptId, '13800018011', '替班持有人');
        $deleteRoleId = $this->addRole('待删角色', 'self');
        $replacementRoleId = $this->addRole('停用替班角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $deleteRoleId]);
        $this->conn->executeStatement('UPDATE sand_system_role SET status = 2 WHERE id = ?', [$replacementRoleId]);

        try {
            $this->roles()->remove($deleteRoleId, $replacementRoleId, $this->actor(), 'req-disabled-replacement', '127.0.0.1', 'phpunit');
            self::fail('停用角色不能接手被删角色的用户');
        } catch (OrgException $error) {
            self::assertArrayHasKey('replacement_role_id', $error->fields);
        }
    }

    private function users(): UserService
    {
        return new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }

    private function roles(): RoleService
    {
        return new RoleService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }

    private function actor(): OrgActor
    {
        $suffix = (string) random_int(10000000, 99999999);
        $deptId = $this->addDept('操作者部门' . $suffix);
        $userId = $this->addUser($deptId, '138' . $suffix, '测试账号');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = true, is_admin = true WHERE id = ?', [$userId]);
        $sessionId = $this->addSudoSession($userId);

        return new OrgActor($userId, '测试账号', null, true, ['*'], $sessionId);
    }

    private function addSudoSession(int $userId): int
    {
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return (int) $this->conn->lastInsertId();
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

    private function revokedReason(int $userId, string $token): ?string
    {
        $reason = $this->conn->fetchOne(
            'SELECT revoked_reason FROM sand_system_session WHERE user_id = ? AND token_hash = ?',
            [$userId, hash('sha256', $token)],
        );

        return is_string($reason) ? $reason : null;
    }

    private function isAdmin(int $userId): bool
    {
        $value = $this->conn->fetchOne('SELECT is_admin FROM sand_system_user WHERE id = ?', [$userId]);

        return in_array($value, [true, 1, '1', 't'], true);
    }

    private function authzVersion(int $userId): int
    {
        return OrgSql::int($this->conn->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = ?',
            [$userId],
        ));
    }
}
